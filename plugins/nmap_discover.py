#!/usr/bin/env python3
"""
Example Tiny Tickets CI discovery plugin using nmap.

Receives the discovery context JSON on stdin and prints a JSON array of full
Tiny Tickets CI definitions on stdout. Requires nmap and (for OS fingerprinting)
the privileges nmap needs (typically root/CAP_NET_RAW). If OS detection is not
permitted, nmap still reports open services and the plugin falls back to
service banners / admin defaults.

Context fields (see bin/ci-discovery --help):
  ipRanges [], location, owner, tenant, defaults {...}, params {...}
"""
import json
import shutil
import subprocess
import sys
import xml.etree.ElementTree as ET


def fail(message):
    sys.stderr.write(message + "\n")
    sys.exit(1)


def flatten(values):
    out = []
    for value in values or []:
        for part in str(value).replace(",", " ").split():
            if part.strip():
                out.append(part.strip())
    return out


def parse_nmap(xml_text):
    try:
        root = ET.fromstring(xml_text)
    except ET.ParseError as exc:
        fail(f"Unable to parse nmap XML: {exc}")
    hosts = []
    for host in root.findall("host"):
        status = host.find("status")
        if status is not None and status.get("state") != "up":
            continue
        ip_addr = ""
        mac_addr = ""
        for address in host.findall("address"):
            if address.get("addrtype") == "ipv4" and not ip_addr:
                ip_addr = address.get("addr", "")
            elif address.get("addrtype") == "ipv6" and not ip_addr:
                ip_addr = address.get("addr", "")
            elif address.get("addrtype") == "mac":
                mac_addr = address.get("addr", "")
        hostname = ""
        hostnames = host.find("hostnames")
        if hostnames is not None:
            hn = hostnames.find("hostname")
            if hn is not None:
                hostname = hn.get("name", "")
        os_name = ""
        vendor = ""
        oses = host.find("os")
        if oses is not None:
            best = None
            for match in oses.findall("osmatch"):
                accuracy = int(match.get("accuracy", "0") or 0)
                if best is None or accuracy > best[0]:
                    best = (accuracy, match.get("name", ""))
                for osclass in match.findall("osclass"):
                    if not vendor:
                        vendor = osclass.get("vendor", "") or osclass.get("osfamily", "")
            if best and best[0] > 0:
                os_name = best[1]
        services = []
        products = []
        ports = host.find("ports")
        if ports is not None:
            for port in ports.findall("port"):
                state = port.find("state")
                if state is None or state.get("state") != "open":
                    continue
                service = port.find("service")
                name = service.get("name", "unknown") if service is not None else "unknown"
                product = service.get("product", "") if service is not None else ""
                version = service.get("version", "") if service is not None else ""
                portid = port.get("portid", "")
                proto = port.get("protocol", "tcp")
                label = f"{portid}/{proto} {name}"
                if product:
                    label += f" ({product}{(' ' + version) if version else ''})"
                services.append(label)
                if product and not vendor:
                    products.append(product)
        notes_parts = []
        if services:
            notes_parts.append("Open services: " + "; ".join(services))
        if mac_addr:
            notes_parts.append("MAC: " + mac_addr)
        if products:
            notes_parts.append("Detected product: " + ", ".join(sorted(set(products))))
        hosts.append({
            "name": hostname or ip_addr or "discovered-host",
            "type": "server",
            "hostname": hostname,
            "ipAddress": ip_addr,
            "operatingSystem": os_name,
            "vendor": vendor,
            "notes": "\n".join(notes_parts),
        })
    return hosts


def main():
    try:
        context = json.load(sys.stdin)
    except Exception as exc:
        fail(f"Invalid context JSON on stdin: {exc}")
    if not shutil.which("nmap"):
        fail("nmap is not installed or not in PATH")
    ranges = flatten(context.get("ipRanges"))
    if not ranges:
        fail("No ipRanges supplied in context")
    params = context.get("params") or {}
    nmap_bin = params.get("nmapPath") or "nmap"
    extra_args = params.get("nmapArgs")
    if isinstance(extra_args, list):
        extra = [str(a) for a in extra_args]
    elif isinstance(extra_args, str) and extra_args.strip():
        extra = extra_args.split()
    else:
        extra = []
    command = [nmap_bin, "-O", "--osscan-guess", "-sV", "-T4", "-oX", "-", *extra, *ranges]
    try:
        completed = subprocess.run(command, capture_output=True, text=True, timeout=int(params.get("timeout", 900)))
    except subprocess.TimeoutExpired:
        fail("nmap timed out")
    except Exception as exc:
        fail(f"Unable to run nmap: {exc}")
    if completed.returncode != 0 and not completed.stdout.strip():
        fail(f"nmap failed: {completed.stderr.strip() or 'exit ' + str(completed.returncode)}")
    if completed.stderr.strip():
        sys.stderr.write(completed.stderr.strip() + "\n")
    hosts = parse_nmap(completed.stdout)
    json.dump(hosts, sys.stdout, indent=2)
    sys.stdout.write("\n")


if __name__ == "__main__":
    main()
