"""Read the aaPanel panels known by the aaPanel MCP and publish what Lab Monitor watches.

Runs under the MCP account, the only one allowed to read the panel keys. Read-only calls.
Only the fields listed here leave this process: no key, no command, no private URL.
Every server of the MCP configuration is read, so a new panel needs nothing here.
"""
import json
import os
import re
import socket
import sys
import tempfile
from datetime import datetime, timezone
from urllib.parse import urlsplit

sys.dont_write_bytecode = True
sys.path.insert(0, "/opt/mcp-aapanel/code")
from aapanel_mcp.client import aaPanelClient  # noqa: E402
from aapanel_mcp.config import load_config  # noqa: E402

OUTPUT = "/run/devmcp-lab-aapanel/panels.json"
VHOST = "/www/server/panel/vhost/nginx/{}.conf"
PROXIES = "/www/server/panel/data/proxyfile.json"


class Unreadable(Exception):
    pass


def body(answer):
    """Content of an answer, whatever the version of the panel."""
    if isinstance(answer, dict) and "message" in answer and "status" in answer:
        if answer["status"] not in (0, True):
            raise Unreadable(str(answer["message"]).split("\n")[0][:160])
        answer = answer["message"]
    if isinstance(answer, dict) and answer.get("status") is False:
        raise Unreadable(str(answer.get("msg", "refus")).split("\n")[0][:160])
    return answer


def rows(answer):
    answer = body(answer)
    if isinstance(answer, dict):
        answer = answer.get("data")
    if not isinstance(answer, list):
        raise Unreadable("réponse inattendue")
    return [row for row in answer if isinstance(row, dict)]


def first(client, calls):
    """First route that exists on this version of the panel."""
    error = None
    for endpoint, params in calls:
        try:
            return rows(client.request(endpoint, params))
        except Unreadable as problem:
            error = error or problem
    raise error


def text(client, path):
    try:
        answer = body(client.request("/files?action=GetFileBody", {"path": path}))
    except Unreadable:
        return ""
    answer = answer.get("data") if isinstance(answer, dict) else None
    return answer if isinstance(answer, str) else ""


def target(url):
    """Machine and port behind a proxy, without path, account or query."""
    try:
        parts = urlsplit(url.strip())
        if parts.scheme not in ("http", "https") or not parts.hostname or "$" in parts.netloc:
            return None
        return {"host": parts.hostname, "port": parts.port or (443 if parts.scheme == "https" else 80)}
    except ValueError:
        return None


def addresses(host):
    try:
        return sorted({entry[4][0].split("%")[0] for entry in socket.getaddrinfo(host, None, type=socket.SOCK_STREAM)})
    except (OSError, UnicodeError):
        return []


def read(server):
    client = aaPanelClient(server)
    try:
        found = first(client, [("/data?action=getData", {"table": "sites", "type": "-1", "search": "", "p": 1, "limit": 500, "order": ""})])
        try:
            proxied = first(client, [("/v2/mod/proxy/com/get_list", {"p": 1, "limit": 500, "search": ""}),
                                     ("/mod/proxy/com/get_list", {"p": 1, "limit": 500, "search": ""})])
        except Unreadable:
            proxied = []  # This version has no separate list of proxies.
        jobs = first(client, [(route, {"p": 1, "count": 500, "search": "", "type_id": "", "order_param": ""})
                              for route in ("/v2/crontab?action=GetCrontab", "/crontab?action=GetCrontab")])
        try:
            declared = json.loads(text(client, PROXIES) or "[]")
        except ValueError:
            declared = []
        sites, proxies = {}, {}
        for site in found + proxied:
            name = str(site.get("name", ""))
            if not re.fullmatch(r"[\w.*-]{1,253}", name):
                continue
            certificate = site.get("ssl") if isinstance(site.get("ssl"), dict) else {}
            active = str(site.get("status")) in ("1", "True")
            sites[name] = {"name": name, "active": active, "expires": certificate.get("notAfter")}
            if not active:
                continue
            urls = [str(site.get("proxy_pass") or "")]
            urls += [str(entry.get("proxysite", "")) for entry in declared
                     if isinstance(entry, dict) and entry.get("sitename") == name and str(entry.get("type", 1)) == "1"]
            conf = re.sub(r"(?m)#.*$", "", text(client, VHOST.format(name)))
            urls += re.findall(r"\bproxy_pass\s+([^;]+);", conf)
            for place in filter(None, map(target, urls)):
                place["addresses"] = addresses(place["host"])
                proxies[(name, place["host"], place["port"])] = {"site": name, **place}
        crons = [{"name": str(job.get("rname") or job.get("name") or "")[:120], "kind": job.get("sType"),
                  "active": str(job.get("status")) in ("1", "True"),
                  "failed": None if job.get("result") is None else str(job["result"]) == "0",
                  "last": job.get("addtime"), "every": job.get("type"), "step": job.get("where1")} for job in jobs]
        return {"sites": list(sites.values()), "crons": crons, "proxies": list(proxies.values())}
    finally:
        client.close()


def main():
    now = datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
    try:
        with open(OUTPUT, encoding="utf-8") as file:
            before = json.load(file)
    except (OSError, ValueError):
        before = {}
    panels = {}
    for name, server in load_config(os.environ["AAPANEL_CONFIG_PATH"]).servers.items():
        host = urlsplit(server.host).hostname or ""
        panel = {"at": now, "error": None, "addresses": addresses(host)}
        try:
            panel.update(read(server))
        except Exception as error:  # One panel must not hide the others.
            # Keep the last complete reading and its date: its age raises the alert.
            old = before.get(name, {})
            panel = {"sites": [], "crons": [], "proxies": [], **old, "at": old.get("at", now),
                     "addresses": panel["addresses"] or old.get("addresses", []),
                     "error": str(error)[:160] if isinstance(error, Unreadable) else type(error).__name__}
        panels[name] = panel
    descriptor, temporary = tempfile.mkstemp(dir=os.path.dirname(OUTPUT))
    with os.fdopen(descriptor, "w", encoding="utf-8") as file:
        json.dump(panels, file, ensure_ascii=False)
    os.chmod(temporary, 0o640)
    os.replace(temporary, OUTPUT)
    for name, panel in panels.items():
        print(f"{name} : {len(panel['sites'])} sites, {len(panel['crons'])} tâches, {len(panel['proxies'])} reverse proxy"
              + (", résultat des tâches non fourni" if any(cron["active"] and cron["failed"] is None for cron in panel["crons"]) else "")
              + (f", illisible ({panel['error']})" if panel["error"] else ""))
        # Details for the journal, to see what is watched and what is not.
        ends = sorted((site["expires"], site["name"]) for site in panel["sites"] if site["active"] and site["expires"])
        print(f"  {len(ends)} certificats" + (f", premier à expirer : {ends[0][1]} le {ends[0][0]}" if ends else ""))
        for cron in panel["crons"]:
            state = "inactive" if not cron["active"] else {True: "échec", False: "réussie", None: "résultat inconnu"}[cron["failed"]]
            print(f"  tâche {cron['name']} [{cron['kind']}] : {state}, dernière le {cron['last']}")
        for proxy in panel["proxies"]:
            print(f"  {proxy['site']} vers {proxy['host']}:{proxy['port']}")
    return 1 if all(panel["error"] for panel in panels.values()) else 0


if __name__ == "__main__":
    sys.exit(main())
