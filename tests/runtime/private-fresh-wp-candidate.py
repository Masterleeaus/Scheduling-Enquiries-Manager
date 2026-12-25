"""Comparative fresh WP acceptance. Must run inside a disposable private net/mount namespace."""
import errno
import os
import pathlib
import pwd
import socket
import socketserver
import signal
import shlex
import subprocess
import sys
import tempfile
import threading
import time
import urllib.request

repo = pathlib.Path.cwd()
zip_path, wp_root, wp_cli, core_seed = map(pathlib.Path, sys.argv[1:5])
assert core_seed != wp_root and (core_seed / "wp-settings.php").is_file() and not (core_seed / "wp-config.php").exists()
wp_url = "http://127.0.0.1:8080"
fixture_hostname = "tzsem-fixture.test"
outer_hostname = os.environ["TZSEM_OUTER_HOSTNAME"].lower().rstrip(".")
assert os.readlink("/proc/self/ns/uts") != os.environ["TZSEM_OUTER_UTS"]
socket_path = pathlib.Path("/tmp/tzsem-sentinel-mariadb/mysqld.sock")


def command(*args):
    return subprocess.check_output(args, text=True, timeout=10).strip()


def php_cli(*args):
    subprocess.run(("php", str(wp_cli), "--allow-root", f"--path={wp_root}", *args),
                   check=True, timeout=60)


command("hostname", fixture_hostname)
assert socket.gethostname() == fixture_hostname
assert command("ip", "-o", "link", "show").count("\n") == 0
assert ": lo:" in command("ip", "-o", "link", "show")
assert socket_path.resolve(strict=True) == socket_path and socket_path.is_socket()
assert not any(pathlib.Path(path).is_socket() for path in
               ("/run/nscd/socket", "/var/run/nscd/socket")), "shared NSS cache socket"
command("ip", "link", "set", "lo", "up")
# Both veth ends are in this same private namespace. The sink routes never reach a host uplink.
command("ip", "link", "add", "tzsink", "type", "veth", "peer", "name", "tzpeer")
# Set link-local maintenance policy before bringing up either private sink end.
for interface in ("tzsink", "tzpeer"):
    command("ip", "link", "set", "dev", interface, "addrgenmode", "none")
    for option in ("accept_ra", "autoconf", "router_solicitations", "accept_dad"):
        path = pathlib.Path(f"/proc/sys/net/ipv6/conf/{interface}/{option}")
        path.write_text("0\n")
        assert path.read_text().strip() == "0"

fixture_uid = str(pwd.getpwnam("nobody").pw_uid)
families = ((socket.AF_INET, "192.0.2.99", "iptables"),
            (socket.AF_INET6, "2001:db8::99", "ip6tables"))
for family, address, tool in families:
    command(tool, "-N", "TZSEM_SCOPE")
    if family == socket.AF_INET6:
        command(tool, "-A", "TZSEM_SCOPE", "-p", "ipv6-icmp", "-m", "comment", "--comment", "fixture-icmp6")
        for kind in (128, 130, 131, 132, 133, 134, 135, 136, 143):
            command(tool, "-A", "TZSEM_SCOPE", "-o", "tzsink", "-p", "ipv6-icmp",
                    "--icmpv6-type", str(kind), "-m", "comment", "--comment", f"fixture-icmp6-type-{kind}")
    command(tool, "-A", "TZSEM_SCOPE", "-m", "owner", "--uid-owner", fixture_uid,
            "-m", "comment", "--comment", "fixture-uid")
    command(tool, "-A", "TZSEM_SCOPE", "-j", "REJECT")
    command(tool, "-I", "OUTPUT", "1", "!", "-o", "lo", "-j", "TZSEM_SCOPE")

command("ip", "link", "set", "tzsink", "up")
command("ip", "link", "set", "tzpeer", "up")
command("ip", "addr", "add", "192.0.2.1/24", "dev", "tzsink")
# Preserve a routed IPv6 source without joining address-related multicast groups on the sink.
command("ip", "-6", "addr", "add", "2001:db8::1/128", "dev", "lo", "nodad")
command("ip", "-4", "route", "add", "default", "dev", "tzsink")
command("ip", "-6", "route", "add", "default", "dev", "tzsink", "src", "2001:db8::1")
loopback_code = 'import socket,sys; s=socket.create_connection(("::1",int(sys.argv[1])),2); s.sendall(b"x"); s.close()'
with socket.socket(socket.AF_INET6, socket.SOCK_STREAM) as local_v6:
    local_v6.bind(("::1", 0))
    local_v6.listen(1)
    local_v6.settimeout(2)
    command("runuser", "-u", "nobody", "--", sys.executable, "-I", "-c",
            loopback_code, str(local_v6.getsockname()[1]))
    client, _ = local_v6.accept()
    with client:
        client.settimeout(2)
        assert client.recv(1) == b"x"
print("PASS restricted IPv6 loopback remains available", flush=True)


def calibration_counts(tool):
    rows = command(tool, "-nvxL", "TZSEM_SCOPE").splitlines()
    return ([int(row.split()[0]) for row in rows if row.split()[2:3] == ["REJECT"]],
            [int(row.split()[0]) for row in rows if "/* fixture-uid */" in row])


time.sleep(3)
for _, _, tool in families:
    assert calibration_counts(tool) == ([0], [0]), "packet before calibration in private namespace"

probe_code = """import errno, socket, sys
with socket.socket(int(sys.argv[1]), socket.SOCK_DGRAM) as probe:
    try:
        probe.sendto(b'isolated-sentinel', (sys.argv[2], 15353))
    except OSError as error:
        if error.errno not in (errno.EPERM, errno.ECONNREFUSED):
            raise
"""
for family, address, tool in families:
    ip_family = "-4" if family == socket.AF_INET else "-6"
    assert "dev tzsink" in command("ip", ip_family, "route", "get", address)
    command("runuser", "-u", "nobody", "--", sys.executable, "-I", "-c", probe_code,
            str(int(family)), address)
    assert calibration_counts(tool) == ([1], [1]), "expected exactly one fixture-UID deny"
    command(tool, "-Z", "TZSEM_SCOPE")
    assert calibration_counts(tool) == ([0], [0]), "calibration counters did not reset"
    print(f"PASS {tool} restricted-UID non-loopback denial sentinel and counter reset", flush=True)
assert {line.split(": ")[1].split("@")[0] for line in command("ip", "-o", "link", "show").splitlines()} == {"lo", "tzsink", "tzpeer"}

http_observer_path = None


def snapshot(label):
    with counter_lock:
        dns_count = dict(counts)
        category_count = dict(categories)
    sources = {}
    if http_observer_path is not None:
        for bucket in http_observer_path.read_text().splitlines():
            assert bucket in {"plugin-update", "plugin-other", "core-update", "cli-other", "core-other"}, bucket
            sources[bucket] = sources.get(bucket, 0) + 1
    reject_counts = {}
    for tool in ("iptables", "ip6tables"):
        rows = command(tool, "-nvxL", "TZSEM_SCOPE").splitlines()
        reject_counts[tool] = [int(row.split()[0]) for row in rows if row.split()[2:3] == ["REJECT"]]
        if tool == "ip6tables":
            reject_counts["icmp6"] = [int(row.split()[0]) for row in rows if "/* fixture-icmp6 */" in row]
            reject_counts["icmp6-sink-types"] = {
                row.split("fixture-icmp6-type-")[1].split()[0]: int(row.split()[0])
                for row in rows if "fixture-icmp6-type-" in row
            }
    print(f"private phase {label}: DNS={dns_count}; DNS categories={category_count}; PHP HTTP caller buckets={sources}; rule counts={reject_counts}", flush=True)


def run_zip_gate(zip_path, wp_root, env):
    # Only externally observe established output, without editing the required harness or its assertions.
    marks = {
        "PASS installed tree matches the archive": "zip-extracted",
        "PASS plugin activates from the archive": "plugin-activation",
        "PASS clean-install AI check passes on the archive install": "standalone-ai-check",
        "PASS paired Free stale cron has no outbound attempt on the archive install": "paired-cron-check",
        "PASS front page answers 200 with the plugin active": "installed-front-page",
        "[fresh] firewall counters (before_php)": "before-browser-php",
        "[fresh] firewall counters (after_php_healthcheck)": "browser-php-health",
        "[fresh] firewall counters (after_browser)": "browser-finished",
    }
    full_acceptance = env.get("TZSEM_FULL_FREE_ACCEPTANCE") == "1"
    if full_acceptance:
        marks[f"PASS [fresh] full required installed ZIP suite and original stage DB unchanged: {env['CANDIDATE_ZIP_SHA']}"] = "full-fresh"
    observed, observation_failed = set(), []
    with subprocess.Popen(
        ("bash", str(repo / "tests/runtime/clean-install-zip.sh"), str(zip_path), str(wp_root)),
        env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
        start_new_session=True,
    ) as gate:
        def observe():
            try:
                for output in gate.stdout:
                    print(output, end="", flush=True)
                    for marker, label in marks.items():
                        if output.startswith(marker) and label not in observed:
                            observed.add(label)
                            snapshot(label)
            except Exception as error:
                observation_failed.append(type(error).__name__)

        observer = threading.Thread(target=observe, daemon=True)
        observer.start()
        try:
            exit_code = gate.wait(timeout=2400 if full_acceptance else 900)
        except subprocess.TimeoutExpired:
            os.killpg(gate.pid, signal.SIGTERM)
            try:
                gate.wait(timeout=10)
            except subprocess.TimeoutExpired:
                os.killpg(gate.pid, signal.SIGKILL)
                gate.wait(timeout=10)
            raise
        observer.join(timeout=10)
        assert not observer.is_alive() and not observation_failed, observation_failed
    if exit_code == 0:
        assert observed == set(marks.values()), observed
    return exit_code


counts = {"UDP": 0, "TCP": 0}
counter_lock = threading.Lock()
categories = {"fixture": 0, "runner": 0, "loopback": 0, "wporg": 0, "gravatar": 0, "titan": 0, "other": 0}


def dns_category(packet):
    # Parse only the bounded first question name for fixed bucket comparison; never emit names.
    index, labels = 12, []
    end = min(len(packet), 267)
    while index < end:
        size = packet[index]
        index += 1
        if size == 0:
            break
        if size > 63 or index + size > end:
            return "other"
        labels.append(packet[index:index + size])
        index += size
    else:
        return "other"
    name = b".".join(labels).lower()
    if name in (fixture_hostname.encode(), fixture_hostname.split(".")[0].encode()):
        return "fixture"
    if name and name in (outer_hostname.encode(), outer_hostname.split(".")[0].encode()):
        return "runner"
    if name in (b"localhost", b"1.0.0.127.in-addr.arpa"):
        return "loopback"
    for domain, bucket in ((b"wordpress.org", "wporg"), (b"gravatar.com", "gravatar"), (b"titanzero.io", "titan"), (b"titanzero.pro", "titan")):
        if name == domain or name.endswith(b"." + domain):
            return bucket
    return "other"


def deny(request, transport):
    with counter_lock:
        counts[transport] += 1
        categories[dns_category(request)] += 1
    if len(request) < 12:
        return b""
    # Refuse any request without forwarding or recording query content.
    return request[:2] + bytes.fromhex("81850000000000000000")


class DenyUDP(socketserver.BaseRequestHandler):
    def handle(self):
        request, channel = self.request
        response = deny(request, "UDP")
        if response:
            channel.sendto(response, self.client_address)


class DenyTCP(socketserver.StreamRequestHandler):
    def handle(self):
        # Count every connection even where a client never sends a valid question.
        with counter_lock:
            counts["TCP"] += 1
        self.connection.settimeout(2)
        try:
            prefix = self.rfile.read(2)
            if len(prefix) == 2:
                length = int.from_bytes(prefix, "big")
                data = self.rfile.read(length) if length <= 4096 else b""
                with counter_lock:
                    categories[dns_category(data)] += 1
                if len(data) >= 12:
                    reply = data[:2] + bytes.fromhex("81850000000000000000")
                    self.wfile.write(len(reply).to_bytes(2, "big") + reply)
        except (TimeoutError, BrokenPipeError, ConnectionResetError):
            pass


with tempfile.TemporaryDirectory(prefix="tzsem-private-wp-") as tmp:
    mounted = []
    mu_observer = None
    try:
        resolver_target = pathlib.Path("/etc/resolv.conf").resolve(strict=True)
        # Hide privileged runner resolver, D-Bus, Docker and other /run sockets in this mount namespace.
        command("mount", "-t", "tmpfs", "-o", "mode=755,nosuid,nodev", "tmpfs", "/run")
        mounted.append("/run")
        if resolver_target.is_relative_to("/run"):
            resolver_target.parent.mkdir(parents=True, exist_ok=True)
            resolver_target.touch()
        assert not pathlib.Path("/run/systemd/resolve/io.systemd.Resolve").is_socket()
        assert not pathlib.Path("/run/dbus/system_bus_socket").is_socket()
        assert not pathlib.Path("/run/docker.sock").is_socket()
        for destination, content in {
            "/etc/nsswitch.conf": "hosts: files dns\n",
            "/etc/hosts": f"127.0.0.1 localhost {fixture_hostname} tzsem-fixture\n::1 localhost ip6-localhost {fixture_hostname}\n",
            "/etc/resolv.conf": "nameserver 127.0.0.53\noptions attempts:1 timeout:1\n",
        }.items():
            source = pathlib.Path(tmp) / pathlib.Path(destination).name
            source.write_text(content)
            target = pathlib.Path(destination).resolve(strict=True)
            command("mount", "--bind", str(source), str(target))
            mounted.append(str(target))
            assert pathlib.Path(destination).read_text() == content
        with socketserver.ThreadingUDPServer(("127.0.0.53", 53), DenyUDP) as udp, \
             socketserver.ThreadingTCPServer(("127.0.0.53", 53), DenyTCP) as tcp:
            for dns in (udp, tcp):
                dns.daemon_threads = True
                threading.Thread(target=dns.serve_forever, daemon=True).start()
            probe_query = bytes.fromhex("545a01000001000000000000") + b"\x08sentinel\x05tzsem\x04test\x00\x00\x01\x00\x01"
            for sock_type in (socket.SOCK_DGRAM, socket.SOCK_STREAM):
                with socket.socket(socket.AF_INET, sock_type) as probe:
                    probe.settimeout(4)
                    probe.connect(("127.0.0.53", 53))
                    probe.sendall((len(probe_query).to_bytes(2, "big") if sock_type == socket.SOCK_STREAM else b"") + probe_query)
                    if sock_type == socket.SOCK_STREAM:
                        with probe.makefile("rb") as reply:
                            assert reply.read(2) == b"\x00\x0c"
                            response = reply.read(12)
                    else:
                        response = probe.recv(1024)
                    assert response[:4] == bytes.fromhex("545a8185")
            with counter_lock:
                assert counts == {"UDP": 1, "TCP": 1}, counts
                counts.update(UDP=0, TCP=0)
                categories.update({key: 0 for key in categories})
            resolved = {result[4][0] for result in socket.getaddrinfo(fixture_hostname, None)}
            assert resolved and resolved <= {"127.0.0.1", "::1"}
            assert counts == {"UDP": 0, "TCP": 0}, "private fixture hostname unexpectedly used DNS"
            snapshot("sentinels-reset")
            # An independent blank/data-only Chromium run uses a new disposable profile as the same restricted UID.
            nobody = pwd.getpwnam("nobody")
            baseline_home = pathlib.Path(tmp) / "browser-home"
            baseline_home.mkdir(mode=0o700)
            os.chmod(tmp, 0o755)
            os.chown(baseline_home, nobody.pw_uid, nobody.pw_gid)
            blank_code = """
const { chromium } = require('playwright');
(async () => {
  const browser = await chromium.launch({headless: true,
    args: ['--disable-background-networking', '--disable-component-update', '--disable-sync', '--no-first-run']});
  try {
    const page = await browser.newPage();
    await page.goto('data:text/html,<title>blank fixture</title>');
    if (await page.title() !== 'blank fixture') throw Error('local baseline did not render');
    await new Promise(resolve => setTimeout(resolve, 2000));
  } finally { await browser.close(); }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
"""
            subprocess.run(
                ("runuser", "-u", "nobody", "--", "env", "-i", f"HOME={baseline_home}",
                 f"PATH={os.environ['PATH']}", f"NODE_PATH={os.environ['NODE_PATH']}",
                 f"PLAYWRIGHT_BROWSERS_PATH={os.environ['PLAYWRIGHT_BROWSERS_PATH']}", "node", "-e", blank_code),
                check=True, timeout=25,
            )
            snapshot("blank-browser")
            # These calls operate only on the disposable DB via its dedicated Unix socket.
            php_cli("config", "create", "--dbname=tzsem_sentinel", "--dbuser=fixture",
                    "--dbpass=tzsem-fixture-only", f"--dbhost=localhost:{socket_path}", "--skip-check")
            snapshot("wp-config")
            php_cli("core", "install", f"--url={wp_url}", "--title=Private ZIP CI",
                    "--admin_user=fixture-admin", "--admin_password=fixture-only-test-pass",
                    "--admin_email=fixture@example.test", "--skip-email")
            snapshot("wp-install")
            http_observer_path = pathlib.Path(tmp) / "http-source-counts"
            http_observer_path.touch(mode=0o622, exist_ok=False)
            os.chmod(http_observer_path, 0o622)
            mu_dir = wp_root / "wp-content" / "mu-plugins"
            mu_dir.mkdir(exist_ok=True)
            mu_observer = mu_dir / "zz-tzsem-http-source-observer.php"
            assert not mu_observer.exists()
            php_observer = "<?php\n// Temporary comparative fixture observer. Never change or short-circuit an outbound request.\nadd_filter('http_request_args', static function ($args) {\n    $plugin = $core_update = $cli = false;\n    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {\n        $file = $frame['file'] ?? '';\n        $name = $frame['function'] ?? '';\n        $plugin = $plugin || false !== strpos($file, '/plugins/titan-zero-scheduling-enquiries-manager/');\n        $cli = $cli || 0 === strpos($file, 'phar://');\n        $core_update = $core_update || in_array($name, array('wp_version_check', 'wp_update_plugins', 'wp_update_themes', '_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes'), true);\n    }\n    $bucket = $plugin ? ($core_update ? 'plugin-update' : 'plugin-other') :\n        ($core_update ? 'core-update' : ($cli ? 'cli-other' : 'core-other'));\n    if (false === file_put_contents('__FIXTURE_LOG__', $bucket . \"\\n\", FILE_APPEND | LOCK_EX)) {\n        throw new RuntimeException('private fixture HTTP source counter not writable');\n    }\n    return $args;\n}, PHP_INT_MIN, 1);\n"
            update_pause = "\n// Scheduling housekeeping is outside this disposable plugin behavior fixture.\n// Remove only the exact WP core update callbacks. Do not filter HTTP destinations or requests.\n$tzsem_fixture_pause_core_updates = static function () {\n    $callbacks = array(\n        'init' => array('wp_schedule_update_checks'),\n        'admin_init' => array('_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes'),\n        'load-plugins.php' => array('wp_update_plugins'),\n        'load-themes.php' => array('wp_update_themes'),\n        'load-update.php' => array('wp_update_plugins', 'wp_update_themes'),\n        'load-update-core.php' => array('wp_update_plugins', 'wp_update_themes'),\n        'wp_version_check' => array('wp_version_check'),\n        'wp_update_plugins' => array('wp_update_plugins'),\n        'wp_update_themes' => array('wp_update_themes'),\n        'wp_maybe_auto_update' => array('wp_maybe_auto_update'),\n    );\n    foreach ($callbacks as $hook => $functions) {\n        foreach ($functions as $function) {\n            $priority = has_action($hook, $function);\n            if (false !== $priority) {\n                remove_action($hook, $function, $priority);\n            }\n        }\n    }\n};\n$tzsem_fixture_pause_core_updates();\nforeach (array('muplugins_loaded', 'plugins_loaded', 'init', 'admin_init') as $tzsem_fixture_update_phase) {\n    add_action($tzsem_fixture_update_phase, $tzsem_fixture_pause_core_updates, PHP_INT_MIN);\n}\n"
            mu_observer.write_text(php_observer.replace("__FIXTURE_LOG__", str(http_observer_path)) + update_pause)
            os.chmod(mu_observer, 0o644)
            with subprocess.Popen(("php", "-S", "127.0.0.1:8080", "-t", str(wp_root))) as wp_server:
                try:
                    for _ in range(30):
                        try:
                            with urllib.request.build_opener(urllib.request.ProxyHandler({})).open(wp_url, timeout=2) as res:
                                assert res.status == 200
                                break
                        except OSError:
                            time.sleep(.3)
                    else:
                        raise AssertionError("private WordPress fixture did not become ready")
                    snapshot("wp-healthcheck")
                    php_cli("option", "get", "home")
                    snapshot("no-plugin-wp-cli-home-read")
                    cli_adapter = pathlib.Path(tmp) / "offline-wp-cli"
                    cli_wrapper = "#!/bin/bash\nset -euo pipefail\npositional=()\nfor arg in \"$@\"; do\n  [[ \"$arg\" == -* ]] || positional+=(\"$arg\")\ndone\nif [[ \"${positional[0]:-}\" == plugin && \"${positional[1]:-}\" == list ]]; then\n  set -- \"$@\" --skip-update-check\nfi\nexec php __FIXTURE_WPCLI__ \"$@\"\n"
                    cli_adapter.write_text(cli_wrapper.replace("__FIXTURE_WPCLI__", shlex.quote(str(wp_cli))))
                    cli_adapter.chmod(0o755)
                    env = os.environ | {"WP_URL": wp_url, "WP_CLI": str(cli_adapter), "RUN_CANDIDATE_BROWSER_E2E": "1"}
                    full_acceptance = env.get("TZSEM_FULL_FREE_ACCEPTANCE") == "1"
                    if full_acceptance:
                        if env.get("TZSEM_FULL_SOURCE_SHA") != command("git", "rev-parse", "HEAD"):
                            raise RuntimeError("full Free fixture source pin mismatch")
                        if os.readlink("/proc/self/ns/net") == env["TZSEM_OUTER_NET"]:
                            raise RuntimeError("full Free fixture must use a private network namespace")
                        full_defaults = pathlib.Path(tmp) / "full-free.cnf"
                        fd = os.open(full_defaults, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
                        with os.fdopen(fd, "w") as f:
                            f.write("[client]\nprotocol=socket\nsocket=" + str(socket_path) + "\nuser=root\npassword=diagnostic-disposable-root\n")
                        env["TZSEM_FULL_MYSQL_DEFAULTS"] = str(full_defaults)
                    exit_code = run_zip_gate(zip_path, wp_root, env)
                finally:
                    wp_server.terminate()
                    wp_server.wait(timeout=10)
            snapshot("after-unchanged-zip-gate")
            # Comparative WP-CLI control runs after measurement so it cannot prime the real fixture's cache.
            php_cli("plugin", "list", "--skip-plugins", "--status=active", "--field=name", "--skip-update-check")
            snapshot("after-core-only-plugin-list-control")
            counters = {}
            for tool in ("iptables", "ip6tables"):
                rows = command(tool, "-nvxL", "TZSEM_SCOPE").splitlines()
                counters[tool] = [int(row.split()[0]) for row in rows if row.split()[2:3] == ["REJECT"]]
            print(f"private scoped DNS attempts: {counts}; non-loopback rejects: {counters}", flush=True)
            assert counts == {"UDP": 0, "TCP": 0}, counts
            assert counters == {"iptables": [0], "ip6tables": [0]}, counters
            assert exit_code == 0, "unchanged clean-install/browser gate failed"
            # Use unchanged old-version provision/upgrade/downgrade/browser gates on the very same ZIP.
            # Only substitute pre-fetched core for the fixture's "core download" and reuse the private observer.
            upgrade_home = pathlib.Path(tmp) / "upgrade-home"
            upgrade_home.mkdir(mode=0o700)
            config = upgrade_home / ".my.cnf"
            config.write_text("[client]\nprotocol=socket\nsocket=" + str(socket_path) +
                              "\nuser=root\npassword=diagnostic-disposable-root\n")
            config.chmod(0o600)
            upgrade_cli = pathlib.Path(tmp) / "offline-upgrade-cli"
            upgrade_adapter = r"""#!/bin/bash
set -euo pipefail
positional=()
wp_path=""
for arg in "$@"; do
  case "$arg" in
    --path=*) wp_path="${arg#--path=}" ;;
    -*) ;;
    *) positional+=("$arg") ;;
  esac
done
command_name="${positional[0]:-} ${positional[1]:-}"
if [[ "$command_name" == "core download" ]]; then
  [[ "$wp_path" =~ ^/tmp/tzsem-upg\.[[:alnum:]]+/wp/\.tzsem-core\.[[:alnum:]]+$ ]] || exit 2
  [[ "$(realpath -e "$wp_path")" == "$wp_path" && -z "$(ls -A "$wp_path")" ]] || exit 2
  cp -a -- __CORE_SEED__/. "$wp_path/"
  exit
fi
if [[ "$command_name" == "config create" && "$wp_path" =~ ^/tmp/tzsem-upg\.[[:alnum:]]+/wp$ ]]; then
  [[ "$(realpath -e "$wp_path")" == "$wp_path" ]] || exit 2
  __FRESH_CLI__ "$@"
  mkdir -p "$wp_path/wp-content/mu-plugins"
  observer="$wp_path/wp-content/mu-plugins/zz-tzsem-http-source-observer.php"
  [[ ! -e "$observer" ]] || exit 2
  cp -- __MU_OBSERVER__ "$observer"
  exit
fi
exec __FRESH_CLI__ "$@"
"""
            replacements = {
                "__CORE_SEED__": core_seed, "__FRESH_CLI__": cli_adapter, "__MU_OBSERVER__": mu_observer,
            }
            for marker, path in replacements.items():
                upgrade_adapter = upgrade_adapter.replace(marker, shlex.quote(str(path)))
            upgrade_cli.write_text(upgrade_adapter)
            upgrade_cli.chmod(0o755)
            upgrade_env = env | {
                "HOME": str(upgrade_home), "WP_CLI": str(upgrade_cli), "NEW_PLUGIN_ZIP": str(zip_path),
                "UPGRADE_E2E": "1", "UPGRADE_E2E_PORT": "8090", "UPGRADE_CANDIDATE_BROWSER": "1",
                "TZSEM_RT_DB_HOST": f"localhost:{socket_path}", "TZSEM_RT_DB_GRANT_HOST": "localhost",
            }
            upgrade_result = subprocess.run(
                ("bash", str(repo / "tests/runtime/upgrade-from-3.0.128.sh")),
                env=upgrade_env, timeout=2400 if full_acceptance else 900, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
            )
            print(upgrade_result.stdout, end="", flush=True)
            assert upgrade_result.returncode == 0 and not any(
                line.startswith("FAIL ") for line in upgrade_result.stdout.splitlines()
            ), "unchanged upgrade/browser gate failed"
            for marker in (
                f"Candidate ZIP sha256: {os.environ['CANDIDATE_ZIP_SHA']}",
                "PASS [upgraded] browser receives the booking mode outcome",
                "PASS [upgraded] enquiry and consent receipt are stored locally",
                "PASS [upgraded] reschedule is stored locally with one receipt",
                "PASS [upgraded] WordPress HTTP, Titan connector and OS egress attempts are zero",
            ):
                assert marker in upgrade_result.stdout, marker
            if full_acceptance:
                marker = f"PASS [upgraded] full required installed ZIP suite and original stage DB unchanged: {env['CANDIDATE_ZIP_SHA']}"
                if marker not in upgrade_result.stdout.splitlines():
                    raise RuntimeError("full upgraded acceptance marker missing")
            snapshot("after-unchanged-upgrade-gate")
            for tool in ("iptables", "ip6tables"):
                assert calibration_counts(tool) == ([0], [0]), tool
            assert counts == {"UDP": 0, "TCP": 0}, counts
            for dns in (udp, tcp):
                dns.shutdown()
    finally:
        if mu_observer is not None:
            mu_observer.unlink(missing_ok=True)
        for target in reversed(mounted):
            command("umount", target)
