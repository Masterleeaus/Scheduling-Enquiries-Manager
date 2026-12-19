"""Loopback-only namespace capability check; never runs WordPress or changes its gate."""
import errno
import pathlib
import shutil
import socket
import subprocess
import tempfile
import sys


def command(*args):
    return subprocess.check_output(args, text=True, timeout=10).strip()


assert command("ip", "-o", "link", "show").count("\n") == 0
assert ": lo:" in command("ip", "-o", "link", "show")
command("ip", "link", "set", "lo", "up")
for family in ("-4", "-6"):
    assert not command("ip", family, "route", "show", "default")

with tempfile.TemporaryDirectory(prefix="tzsem-dns-") as tmp:
    configs = {
        "/etc/nsswitch.conf": "hosts: files dns\n",
        "/etc/resolv.conf": "nameserver 127.0.0.53\noptions attempts:1 timeout:1\n",
    }
    mounted = []
    try:
        for dest, content in configs.items():
            path = pathlib.Path(tmp) / pathlib.Path(dest).name
            path.write_text(content)
            target = pathlib.Path(dest).resolve(strict=True)
            command("mount", "--bind", str(path), str(target))
            mounted.append(str(target))
            assert pathlib.Path(dest).read_text() == content

        assert not any(pathlib.Path(path).is_socket() for path in
                       ("/run/nscd/socket", "/var/run/nscd/socket")), "unexpected shared NSS cache socket"
        # getent ahostsv4 may use AI_ADDRCONFIG, which suppresses lookups in a loopback-only namespace.
        # An explicit IPv4 getaddrinfo request without that flag exercises the same NSS hosts policy.
        query_code = """import socket, sys
try:
    socket.getaddrinfo("sentinel.tzsem.test", None, socket.AF_INET, socket.SOCK_STREAM, 0, 0)
except socket.gaierror as error:
    print("expected-nxdomain" if error.errno == socket.EAI_NONAME else f"gai-status-{error.errno}")
    sys.exit(2 if error.errno == socket.EAI_NONAME else 3)
print("unexpected-resolution")
sys.exit(4)
"""
        def read_exact(sock, count):
            data = b""
            while len(data) < count:
                chunk = sock.recv(count - len(data))
                if not chunk:
                    raise AssertionError("local DNS test stream ended early")
                data += chunk
            return data

        observed = {"UDP": 0, "TCP": 0}
        for transport, sock_type in (("UDP", socket.SOCK_DGRAM), ("TCP", socket.SOCK_STREAM)):
            # Reconfigure only the private fixture's bound resolv.conf inode between child runs.
            path = pathlib.Path(tmp) / "resolv.conf"
            path.write_text(configs["/etc/resolv.conf"] +
                            ("options use-vc\n" if transport == "TCP" else ""))
            assert ("use-vc" in pathlib.Path("/etc/resolv.conf").read_text()) == (transport == "TCP")
            with socket.socket(socket.AF_INET, sock_type) as dns:
                dns.bind(("127.0.0.53", 53))
                dns.settimeout(4)
                if transport == "TCP":
                    dns.listen(1)
                with subprocess.Popen(
                    (sys.executable, "-I", "-c", query_code),
                    stdout=subprocess.PIPE,
                    stderr=subprocess.DEVNULL,
                    text=True,
                ) as lookup:
                    try:
                        if transport == "UDP":
                            request, peer = dns.recvfrom(1024)
                        else:
                            conn, _ = dns.accept()
                    except TimeoutError:
                        if lookup.poll() is None:
                            lookup.kill()
                            lookup.wait(timeout=4)
                        message = lookup.stdout.read().strip()
                        raise AssertionError(
                            f"private DNS saw no {transport} query; NSS child exit={lookup.returncode} status={message}"
                        ) from None
                    if transport == "TCP":
                        with conn:
                            conn.settimeout(4)
                            length = int.from_bytes(read_exact(conn, 2), "big")
                            assert 12 < length <= 1024
                            request = read_exact(conn, length)
                            assert request[12:].startswith(b"\x08sentinel\x05tzsem\x04test\x00")
                            reply = request[:2] + bytes.fromhex("81830001000000000000") + request[12:]
                            conn.sendall(len(reply).to_bytes(2, "big") + reply)
                    else:
                        assert request[12:].startswith(b"\x08sentinel\x05tzsem\x04test\x00")
                        dns.sendto(request[:2] + bytes.fromhex("81830001000000000000") + request[12:], peer)
                    observed[transport] += 1
                    status, _ = lookup.communicate(timeout=4)
                    assert lookup.returncode == 2 and status.strip() == "expected-nxdomain"
            print(f"PASS private NSS {transport} DNS query observed on loopback and answered NXDOMAIN")
        assert observed == {"UDP": 1, "TCP": 1}

        # Distinct synthetic loopback port. Check that both family counters really see a deny.
        for family, addr, tool in (
            (socket.AF_INET, "127.0.0.1", "iptables"),
            (socket.AF_INET6, "::1", "ip6tables"),
        ):
            command(tool, "-N", "TZSEM_SENTINEL")
            command(tool, "-A", "TZSEM_SENTINEL", "-j", "REJECT")
            command(tool, "-I", "OUTPUT", "1", "-p", "udp", "--dport", "15353",
                    "-d", addr, "-j", "TZSEM_SENTINEL")
            with socket.socket(family, socket.SOCK_DGRAM) as udp:
                try:
                    udp.sendto(b"synthetic", (addr, 15353))
                except OSError as error:
                    if error.errno not in (errno.EPERM, errno.ECONNREFUSED):
                        raise
                    # The exact REJECT counter below is required even on synchronous denial.
            rows = command(tool, "-nvxL", "TZSEM_SENTINEL").splitlines()
            rejects = [int(row.split()[0]) for row in rows if row.split()[2:3] == ["REJECT"]]
            assert rejects == [1], rows
            command(tool, "-Z", "TZSEM_SENTINEL")
            reset = command(tool, "-nvxL", "TZSEM_SENTINEL").splitlines()
            assert [int(row.split()[0]) for row in reset if row.split()[2:3] == ["REJECT"]] == [0], reset
            print(f"PASS {tool} counted one rejected loopback sentinel and reset its private counter")
    finally:
        for dest in reversed(mounted):
            command("umount", dest)

# The service exposes one filesystem Unix socket; there is no port published by the workflow.
db_dir = pathlib.Path("/tmp/tzsem-sentinel-mariadb")
db_socket = db_dir / "mysqld.sock"
assert db_socket.resolve(strict=True) == db_socket and db_socket.is_socket()
assert [entry.name for entry in db_dir.iterdir() if entry.is_socket()] == ["mysqld.sock"]
with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as tcp:
    tcp.settimeout(2)
    assert tcp.connect_ex(("127.0.0.1", 3306)) == errno.ECONNREFUSED
with socket.socket(socket.AF_INET6, socket.SOCK_STREAM) as tcp:
    tcp.settimeout(2)
    assert tcp.connect_ex(("::1", 3306)) == errno.ECONNREFUSED
assert command("runuser", "-u", "nobody", "--", "id", "-un") == "nobody"
client = shutil.which("mariadb") or shutil.which("mysql")
assert client, "runner lacks a MariaDB-compatible client"
query = command(
    "runuser", "-u", "nobody", "--", "env", "-i", "MYSQL_PWD=tzsem-fixture-only",
    client, "--no-defaults", "--protocol=SOCKET", f"--socket={db_socket}",
    "--user=fixture", "--database=tzsem_sentinel", "--connect-timeout=3",
    "--batch", "--skip-column-names", "-e", "SELECT DATABASE(), 42",
)
assert query == "tzsem_sentinel\t42"
print("PASS unprivileged private-namespace fixture read via dedicated MariaDB Unix socket; no TCP listener")
