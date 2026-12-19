"""Loopback-only namespace capability check; never runs WordPress or changes its gate."""
import pathlib
import socket
import subprocess
import tempfile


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
            command("mount", "--bind", str(path), dest)
            mounted.append(dest)
            assert pathlib.Path(dest).read_text() == content

        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as dns:
            dns.bind(("127.0.0.53", 53))
            dns.settimeout(4)
            with subprocess.Popen(
                ("getent", "ahostsv4", "sentinel.tzsem.test"),
                stdout=subprocess.DEVNULL,
            ) as lookup:
                request, peer = dns.recvfrom(1024)
                qname = b"\x08sentinel\x05tzsem\x04test\x00"
                assert request[12:].startswith(qname)
                dns.sendto(
                    request[:2] + bytes.fromhex("81830001000000000000") + request[12:],
                    peer,
                )
                assert lookup.wait(timeout=4) == 2
        print("PASS private NSS DNS query observed on loopback and answered NXDOMAIN")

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
                except ConnectionRefusedError:
                    pass  # A local reject can be surfaced synchronously.
            rows = command(tool, "-nvxL", "TZSEM_SENTINEL").splitlines()
            rejects = [int(row.split()[0]) for row in rows if row.split()[2:3] == ["REJECT"]]
            assert rejects == [1], rows
            print(f"PASS {tool} counted exactly one rejected loopback sentinel")
    finally:
        for dest in reversed(mounted):
            command("umount", dest)
