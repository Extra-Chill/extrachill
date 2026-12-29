#!/usr/bin/env python3
"""Refresh the committed nginx search crawler ranges from operator feeds."""

import ipaddress
import json
from pathlib import Path
from urllib.request import urlopen

FEEDS = {
    "Googlebot": "https://developers.google.com/static/search/apis/ipranges/googlebot.json",
    "bingbot": "https://www.bing.com/toolbox/bingbot.json",
    "OAI-SearchBot": "https://openai.com/searchbot.json",
    "ChatGPT-User": "https://openai.com/chatgpt-user.json",
}
BEGIN = "    # BEGIN generated search crawler ranges\n"
END = "    # END generated search crawler ranges\n"


def main():
    rows = []
    seen = set()
    for bot, url in FEEDS.items():
        with urlopen(url, timeout=30) as response:
            prefixes = json.load(response)["prefixes"]
        if not isinstance(prefixes, list) or not prefixes:
            raise ValueError(f"{bot}: expected a non-empty prefix list")
        networks = set()
        for prefix in prefixes:
            fields = prefix.keys() & {"ipv4Prefix", "ipv6Prefix"}
            if len(fields) != 1:
                raise ValueError(f"{bot}: expected one address family in {prefix}")
            field = fields.pop()
            network = ipaddress.ip_network(prefix[field])
            if network.version != int(field[3]) or not network.is_global or network.prefixlen == 0:
                raise ValueError(f"{bot}: unexpected public prefix {network}")
            networks.add(network)
        rows.append(f"    # {bot}: {url}\n")
        for network in sorted(networks - seen, key=lambda n: (n.version, n.network_address, n.prefixlen)):
            rows.append(f"    {network} 1;\n")
        seen.update(networks)

    path = Path(__file__).resolve().parent / "conf.d" / "bot-blocking.conf"
    original = path.read_text()
    if original.count(BEGIN) != 1 or original.count(END) != 1:
        raise ValueError("expected exactly one generated block in bot-blocking.conf")
    before, block = original.split(BEGIN)
    _, after = block.split(END)
    updated = before + BEGIN + "".join(rows) + END + after
    if updated != original:
        path.write_text(updated)


if __name__ == "__main__":
    main()
