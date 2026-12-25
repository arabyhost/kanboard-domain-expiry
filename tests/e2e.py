#!/usr/bin/env python3
"""Drives a real Kanboard, in Docker, with a stand-in for the registries.

    python3 tests/e2e.py v1.2.60
    python3 tests/e2e.py latest live     asks the real registries too
"""
import base64
import html
import http.cookiejar
import http.server
import json
import pathlib
import re
import shutil
import subprocess
import sys
import tempfile
import threading
import time
import urllib.parse
import urllib.request

PLUGIN = pathlib.Path(__file__).resolve().parent.parent
VERSION = sys.argv[1] if len(sys.argv) > 1 else "latest"
SITE = "http://127.0.0.1:8085"
RULE = r"\Kanboard\Plugin\DomainExpiry\Action\DomainDueDate"
DAY = 86400
NOW = int(time.time())
FAR, NEAR, SOON = NOW + 400 * DAY, NOW + 40 * DAY, NOW + 12 * DAY + 3600

asked, wait = [], [0]


def record(expires=None, registrar="Example Registrar, Inc.", status=("active",)):
    answer = {"objectClassName": "domain", "status": list(status), "events": [{"eventAction": "registration", "eventDate": "2001-01-01T00:00:00Z"}],
              "entities": [{"roles": ["abuse"]}, {"roles": ["registrar"], "vcardArray": ["vcard", [["version", {}, "text", "4.0"], ["fn", {}, "text", registrar]]]}]}
    if expires:
        answer["events"].append({"eventAction": "expiration", "eventDate": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(expires))})
    return answer


domains = {
    "example.com": record(FAR), "example.net": record(NEAR, "Evil <b>Names</b>"), "example.co.uk": record(SOON, status=["Client Hold", "active"]), "co.uk": record(),
    "late.com": record(NOW - 5 * DAY, status=["redemption period", "pending delete"]), "quiet.org": record(), "xn--pgbep1f.com": record(FAR), "busy.org": 503,
    **{f"slow{i}.net": record(FAR) for i in range(8)},
}


class Registry(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == "/dns.json":
            here = f"http://{self.headers['Host']}/"
            code, body = 200, {"services": [[["com", "net", "org"], ["http://not-used.invalid/", here][1:]], [["uk"], [here[:-1]]]]}
        else:
            name = self.path.rsplit("/", 1)[1]
            asked.append(name)
            time.sleep(wait[0])
            found = domains.get(name, 404)
            code, body = (found, {}) if isinstance(found, int) else (200, found)
        data = json.dumps(body).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/rdap+json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def log_message(self, *_):
        pass


def questions():
    new = asked[:]
    asked.clear()
    return new


def check(what, good, seen=None):
    print(("ok   " if good else "FAIL ") + what, "" if good else repr(seen)[:2500], flush=True)
    if not good:
        print(docker("logs", "--tail", "60", "kb"))
        sys.exit(1)


def docker(*arguments):
    done = subprocess.run(["docker", *arguments], capture_output=True, text=True)
    return done.stdout + done.stderr


class Browser:
    def __init__(self, name, password):
        self.web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.submit("AuthController", "login", action="check", username=name, password=password)

    def open(self, controller, action, **query):
        return self.go(f"{SITE}/?" + urllib.parse.urlencode({"controller": controller, "action": action, **query}))

    def go(self, address, data=None):
        with self.web.open(address, urllib.parse.urlencode(data).encode() if data else None, timeout=90) as page:
            return page.read().decode()

    def submit(self, controller, page, query=None, action=None, **fields):
        """Opens a page and sends the first form on it that goes to the action."""
        forms = re.findall(r'<form[^>]*action="([^"]*)"[^>]*>(.*?)</form>', self.open(controller, page, **(query or {})), re.S)
        target, form = next((html.unescape(a), f) for a, f in forms if action is None or action in a)
        token = re.search(r'name="csrf_token" value="([^"]+)"', form)[1]
        return self.go(urllib.parse.urljoin(SITE, target), {"csrf_token": token, **fields})


def rpc(login, method, **params):
    request = urllib.request.Request(f"{SITE}/jsonrpc.php", json.dumps({"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).encode(), {
        "Content-Type": "application/json", "Authorization": "Basic " + base64.b64encode(login.encode()).decode()})
    with urllib.request.urlopen(request, timeout=60) as page:
        reply = json.load(page)
    if reply.get("result") in (None, False):
        check(f"{method} works", False, reply)
    return reply["result"]


registry = http.server.ThreadingHTTPServer(("0.0.0.0", 0), Registry)
threading.Thread(target=registry.serve_forever, daemon=True).start()
work = pathlib.Path(tempfile.mkdtemp())
shutil.copytree(PLUGIN, work / "DomainExpiry", ignore=shutil.ignore_patterns(".git", "tests", "dist"))
config = work / "config.php"
SETTINGS = f"<?php\ndefine('DOMAIN_EXPIRY_REGISTRIES', 'http://host.docker.internal:{registry.server_port}/dns.json');\ndefine('LOG_DRIVER', 'stderr');\n"
config.write_text(SETTINGS)
config.chmod(0o666)
docker("rm", "-f", "kb")
print(docker("run", "-d", "--name", "kb", "-p", "8085:80", "--add-host", "host.docker.internal:host-gateway",
             "-v", f"{config}:/var/www/app/data/config.php", "-v", f"{work / 'DomainExpiry'}:/var/www/app/plugins/DomainExpiry", f"kanboard/kanboard:{VERSION}").strip()[-200:])
for _ in range(60):
    try:
        urllib.request.urlopen(f"{SITE}/?controller=AuthController&action=login", timeout=5).read()
        break
    except OSError:
        time.sleep(1)

admin = Browser("admin", "admin")
check(f"Kanboard {VERSION}, signed in", "logout" in admin.open("DashboardController", "show"))
page = admin.open("PluginController", "show")
check("the plugin is on, and fits this version", "kanboard-domain-expiry" in page and "not compatible" not in page.lower(), page[-3000:])
token = f"jsonrpc:{re.search(r'<strong>([0-9a-f]{40,})</strong>', admin.open('ConfigController', 'api'))[1]}"
project = rpc(token, "createProject", name="Domains")
other = rpc(token, "createProject", name="Website")


def due(task):
    return int(rpc(token, "getTask", task_id=task)["date_due"])


def shown(task):
    text = re.search(r'id="task-summary".*?</section>', admin.open("TaskViewController", "show", task_id=task), re.S)[0]
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", text)), text


def daily():
    out = docker("exec", "-w", "/var/www/app", "kb", "./cli", "trigger:tasks")
    check("the daily job runs", "project_id=" in out and "rror" not in out and "Warning" not in out, out)


def forget(task):
    known = json.loads(rpc(token, "getTaskMetadataByName", task_id=task, name="domain_expiry"))
    rpc(token, "saveTaskMetadata", task_id=task, values={"domain_expiry": json.dumps({**known, "again": 0})})


# The rule, made the way people make it
page = admin.submit("ActionCreationController", "create", {"project_id": project}, action="event", action_name=RULE)
check("the rule is offered, with its three events", all(event in page for event in ("task.cronjob.daily", "task.create", "task.update")), page)
for event in ("task.create", "task.update", "task.cronjob.daily"):
    rpc(token, "createAction", project_id=project, event_name=event, action_name=RULE, params={"duration": "0"})
page = admin.open("ActionController", "index", project_id=project)
check("and is listed", page.count("Set the due date to the day the domain name in the title expires") >= 3, page[-3000:])

# A new task
task = rpc(token, "createTask", title="Renew https://WWW.Example.com/ for Sara", project_id=project)
check("a new task gets the date of its domain", due(task) == FAR and questions() == ["example.com"], (due(task), FAR))
text, _ = shown(task)
check("its page shows the domain, the days and the registrar", all(part in text for part in ("Domain: example.com", "(399 days left)", "Registrar: Example Registrar, Inc.")), text)
rpc(token, "updateTask", id=task, description="Ask Sara first")
check("another change does not ask the registry again", due(task) == FAR and questions() == [])
rpc(token, "updateTask", id=task, title="Renew example.net")
text, raw = shown(task)
check("another domain in the title gives another date", due(task) == NEAR and questions() == ["example.net"], due(task))
check("a registrar's name is only text", "Evil &lt;b&gt;Names" in raw and "<b>Names" not in raw, raw)
rpc(token, "updateTask", id=task, title="No domain any more")
check("without a domain the lines go", "Registrar" not in shown(task)[0] and questions() == [])

# Kinds of names
shop = rpc(token, "createTask", title="Shop", reference="shop.example.co.uk", project_id=project)
text, raw = shown(shop)
check("a name under a domain, from the reference; a hold is said", due(shop) == SOON and "example.co.uk" in text and "On hold" in text and "(12 days left)" in text and "task-date-overdue" in raw, text)
check("co.uk was asked first, the whole name never", questions() == ["co.uk", "example.co.uk"])
arabic = rpc(token, "createTask", title="جدد متجر.com قبل الجمعة", project_id=project)
check("a name in Arabic letters", due(arabic) == FAR and questions() == ["xn--pgbep1f.com"], due(arabic))
late = rpc(token, "createTask", title="late.com", project_id=project)
text, _ = shown(late)
check("an expired domain, and what is worst about it", due(late) == NOW - 5 * DAY and "(expired)" in text and "Waiting to be deleted" in text, text)
for title, words in {"nobody-has-this.com": "Nobody has registered", "quiet.org": "does not publish", "school.edu.eg": "does not publish", "busy.org": "did not answer"}.items():
    odd = rpc(token, "createTask", title=title, project_id=project, date_due="2031-05-06")
    text, _ = shown(odd)
    check(f"{title}: no date is invented, the reason is shown", words in text and time.gmtime(due(odd)).tm_year == 2031, text)
questions()
plain = rpc(token, "createTask", title="Update index.php to 1.2.60, tell sara@example.com", project_id=project)
check("file names, versions and email addresses are not domains", due(plain) == 0 and questions() == [] and "Domain:" not in shown(plain)[0])
free = rpc(token, "createTask", title="example.com", project_id=other)
check("a project without the rule is left alone", due(free) == 0 and questions() == [] and "Domain:" not in shown(free)[0])

# The daily job
rpc(token, "updateTask", id=task, title="Renew example.net")
questions()
daily()
check("what was just asked is not asked again", questions() == [])
forget(task)
domains["example.net"] = record(NEAR + 365 * DAY)
daily()
check("a renewed domain moves the date", due(task) == NEAR + 365 * DAY and questions() == ["example.net"], due(task))
forget(task)
domains["example.net"] = 503
daily()
text, _ = shown(task)
check("a registry that is down changes nothing", due(task) == NEAR + 365 * DAY and "days left" in text, text)
again = json.loads(rpc(token, "getTaskMetadataByName", task_id=task, name="domain_expiry"))["again"]
check("and is asked again soon", 3000 < again - time.time() <= 3600, again)

# Days before
board = rpc(token, "createProject", name="With notice")
rpc(token, "createAction", project_id=board, event_name="task.create", action_name=RULE, params={"duration": "30"})
early = rpc(token, "createTask", title="example.com", project_id=board)
check("30 days before the domain expires", due(early) == FAR - 30 * DAY, due(early))

# Many at once, from slow registries
questions()
wait[0] = 3
started = time.time()
rpc(token, "createAction", project_id=other, event_name="task.create", action_name=RULE, params={"duration": "0"})
rpc(token, "createAction", project_id=other, event_name="task.cronjob.daily", action_name=RULE, params={"duration": "0"})
# Kanboard runs the rules of the projects a signed-in person belongs to.
rpc(token, "addProjectUser", project_id=other, user_id=1, role="project-manager")
column = rpc(token, "getColumns", project_id=other)[0]["id"]
lane = rpc(token, "getActiveSwimlanes", project_id=other)[0]["id"]
admin.submit("TaskBulkController", "show", {"project_id": other, "column_id": column, "swimlane_id": lane}, action="save", swimlane_id=lane, column_id=column,
             color_id="yellow", priority=0, score="", time_estimated="", date_due="", owner_id=0, category_id=0, **{"tags[]": ""},
             tasks="\r\n".join(f"slow{i}.net" for i in range(8)))
took = time.time() - started
slow = {t["title"]: int(t["date_due"]) for t in rpc(token, "getAllTasks", project_id=other, status_id=1) if t["title"].startswith("slow")}
check(f"eight tasks at once, each registry 3 seconds: the page came after {took:.0f}", took < 20 and len(slow) == 8 and 2 <= sum(d == FAR for d in slow.values()) < 8, slow)
wait[0] = 0
daily()
slow = [int(t["date_due"]) for t in rpc(token, "getAllTasks", project_id=other, status_id=1) if t["title"].startswith("slow")]
check("the daily job does the rest", slow == [FAR] * 8, slow)

# Languages
for language, words in {"ar_SY": ("المسجّل:", "الأيام المتبقية: 399", "xn--pgbep1f.com"), "fr_FR": ("Bureau d’enregistrement", "encore 399 jours")}.items():
    admin.submit("UserModificationController", "show", {"user_id": 1}, action="save", id=1, username="admin", name="", email="", theme="light", timezone="UTC", language=language, filter="")
    text, _ = shown(arabic)
    check(f"the page in {language}", all(word in text for word in words), text)
    page = admin.open("ActionController", "index", project_id=project)
    check(f"the rule in {language}", {"ar_SY": "اضبط تاريخ الاستحقاق على يوم انتهاء الدومين", "fr_FR": "Fixer l’échéance au jour où le nom de domaine"}[language] in html.unescape(page))
for language in ("ar_SY", "fr_FR"):
    ours = set(re.findall(r"^    '([^']+)' =>", (PLUGIN / f"Locale/{language}/translations.php").read_text(), re.M))
    used = {word for path in PLUGIN.rglob("*.php") if "Locale" not in path.parts for word in re.findall(r"\bt\('([^']+)'", path.read_text())}
    check(f"{language} has every sentence and no other", ours == used, ours ^ used)

log = docker("logs", "kb")
check("no warnings in the log", not re.search(r"PHP (Warning|Notice|Deprecated|Fatal)|DomainExpiry.*(Warning|Deprecated)", log), log[-2500:])

if "live" in sys.argv:
    config.write_text(SETTINGS.replace("define('DOMAIN_EXPIRY_REGISTRIES'", "// define('DOMAIN_EXPIRY_REGISTRIES'"))
    docker("restart", "kb")
    time.sleep(8)
    for name in ("example.com", "kanboard.org", "bbc.co.uk", "afnic.fr", "egypt.eg"):
        live = rpc(token, "createTask", title=name, project_id=project)
        print("live", name, time.strftime("%Y-%m-%d", time.gmtime(due(live))), "|", shown(live)[0][-330:])
print("all good")
