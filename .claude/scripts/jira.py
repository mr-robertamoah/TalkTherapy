#!/usr/bin/env python3
"""TalkTherapy Jira helper -- talks to this repo's own Jira site with your own API token.

Each repo has its own helper and its own environment variables, so every repo can point at a different
Jira site/board and account (this one: the TalkTherapy SCRUM project). Identity comes from the token at
runtime -- never hardcode an account id, email or name here.

Set these in ~/.profile (the script sources ~/.profile itself when they aren't in the environment):
    export TT_JIRA_SITE=https://<your-site>.atlassian.net
    export TT_JIRA_EMAIL=<the email of the Atlassian account that owns the site>
    export TT_JIRA_API_TOKEN=<token from https://id.atlassian.com/manage-profile/security/api-tokens>
Optional:
    export TT_JIRA_PROJECT=SCRUM      # default SCRUM
    export TT_JIRA_BOARD_ID=<id>      # only for the sprint commands; `boards` lists them

Text passed with --desc/--desc-file and to `comment` is Markdown: paragraphs, # headings, - / * bullets
(indent two spaces to nest), 1. numbered lists, **bold**, *italic*, `code` and [links](https://...).

Examples:
    .claude/scripts/jira.py whoami
    .claude/scripts/jira.py show SCRUM-561 --comments
    .claude/scripts/jira.py search 'project = SCRUM AND status = "To Do" ORDER BY priority DESC'
    .claude/scripts/jira.py create Task "Summary" --desc-file /path/desc.md --labels a,b --priority High
    .claude/scripts/jira.py comment SCRUM-561 --file /path/comment.md
    .claude/scripts/jira.py transition SCRUM-561 "In Progress"
    .claude/scripts/jira.py edit SCRUM-561 --priority High --add-labels sprint-12
    .claude/scripts/jira.py link SCRUM-561 Relates SCRUM-560
"""
import base64
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

NEED = ("TT_JIRA_SITE", "TT_JIRA_EMAIL", "TT_JIRA_API_TOKEN")


# -- env -----------------------------------------------------------------------------------------------
def _load_env():
    if all(os.environ.get(k) for k in NEED):
        return
    profile = os.path.expanduser("~/.profile")
    if os.path.isfile(profile):
        wanted = NEED + ("TT_JIRA_PROJECT", "TT_JIRA_BOARD_ID")
        out = subprocess.run(
            ["bash", "-c", f'. "{profile}" >/dev/null 2>&1; for v in {" ".join(wanted)}; do printf "%s=%s\\n" "$v" "${{!v}}"; done'],
            capture_output=True, text=True,
        ).stdout
        for line in out.splitlines():
            k, _, v = line.partition("=")
            if k in wanted and v:
                os.environ.setdefault(k, v)
    missing = [k for k in NEED if not os.environ.get(k)]
    if missing:
        sys.exit(f"jira: missing env: {', '.join(missing)}\njira: add them to ~/.profile (see the header of this script)")


def _site():
    return os.environ["TT_JIRA_SITE"].rstrip("/")


def _auth():
    raw = f"{os.environ['TT_JIRA_EMAIL']}:{os.environ['TT_JIRA_API_TOKEN']}".encode()
    return base64.b64encode(raw).decode()


def project():
    return os.environ.get("TT_JIRA_PROJECT", "SCRUM")


def api(method, path, payload=None):
    req = urllib.request.Request(
        _site() + path,
        data=json.dumps(payload).encode() if payload is not None else None,
        method=method,
        headers={"Authorization": f"Basic {_auth()}", "Content-Type": "application/json", "Accept": "application/json"},
    )
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            body = r.read().decode()
            return json.loads(body) if body.strip() else {}
    except urllib.error.HTTPError as e:
        hint = ""
        if e.code == 401:
            hint = "\njira: 401 -- the email/token pair is wrong, or the token was revoked or has expired."
        elif e.code == 403:
            hint = "\njira: 403 -- this account can't do that on this project."
        sys.exit(f"jira: HTTP {e.code} on {method} {path}\n{e.read().decode()[:800]}{hint}")
    except urllib.error.URLError as e:
        sys.exit(f"jira: cannot reach {_site()} ({e.reason}). No change was made.")


# -- Markdown -> Atlassian Document Format -------------------------------------------------------------
_INLINE = re.compile(r"(\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\((https?://[^)\s]+)\)|(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*]))")


def _inline(text):
    nodes, pos = [], 0
    for m in _INLINE.finditer(text):
        if m.start() > pos:
            nodes.append({"type": "text", "text": text[pos:m.start()]})
        if m.group(2) is not None:
            nodes.append({"type": "text", "text": m.group(2), "marks": [{"type": "strong"}]})
        elif m.group(3) is not None:
            nodes.append({"type": "text", "text": m.group(3), "marks": [{"type": "code"}]})
        elif m.group(4) is not None:
            nodes.append({"type": "text", "text": m.group(4), "marks": [{"type": "link", "attrs": {"href": m.group(5)}}]})
        else:
            nodes.append({"type": "text", "text": m.group(6), "marks": [{"type": "em"}]})
        pos = m.end()
    if pos < len(text):
        nodes.append({"type": "text", "text": text[pos:]})
    return [n for n in nodes if n["text"]]


_ITEM = re.compile(r"^(\s*)([-*]|\d+[.)])\s+(.*)$")


def _list(lines, i, indent):
    """Parse a (possibly nested) list starting at lines[i] whose markers sit at `indent` spaces."""
    ordered = bool(re.match(r"\d", _ITEM.match(lines[i]).group(2)))
    node = {"type": "orderedList" if ordered else "bulletList", "content": []}
    while i < len(lines):
        m = _ITEM.match(lines[i])
        if not m or len(m.group(1)) < indent:
            break
        if len(m.group(1)) > indent:
            sub, i = _list(lines, i, len(m.group(1)))
            if node["content"]:
                node["content"][-1]["content"].append(sub)
            continue
        if bool(re.match(r"\d", m.group(2))) != ordered:
            break
        text = m.group(3)
        i += 1
        # continuation lines (indented deeper, not a new item)
        while i < len(lines) and lines[i].strip() and not _ITEM.match(lines[i]) and lines[i].startswith(" " * (indent + 2)):
            text += " " + lines[i].strip()
            i += 1
        node["content"].append({"type": "listItem", "content": [{"type": "paragraph", "content": _inline(text)}]})
    return node, i


def md_to_adf(md):
    lines = md.replace("\r\n", "\n").split("\n")
    content, i = [], 0
    while i < len(lines):
        line = lines[i]
        if not line.strip():
            i += 1
            continue
        if line.startswith("```"):
            code, i = [], i + 1
            while i < len(lines) and not lines[i].startswith("```"):
                code.append(lines[i])
                i += 1
            content.append({"type": "codeBlock", "content": [{"type": "text", "text": "\n".join(code) or " "}]})
            i += 1
            continue
        h = re.match(r"^(#{1,6})\s+(.*)$", line)
        if h:
            content.append({"type": "heading", "attrs": {"level": len(h.group(1))}, "content": _inline(h.group(2))})
            i += 1
            continue
        if _ITEM.match(line):
            node, i = _list(lines, i, len(_ITEM.match(line).group(1)))
            content.append(node)
            continue
        para = [line.strip()]
        i += 1
        while i < len(lines) and lines[i].strip() and not _ITEM.match(lines[i]) and not lines[i].startswith(("#", "```")):
            para.append(lines[i].strip())
            i += 1
        content.append({"type": "paragraph", "content": _inline(" ".join(para))})
    return {"type": "doc", "version": 1, "content": content or [{"type": "paragraph", "content": []}]}


def adf_text(node):
    """Flatten ADF to plain text (Jira returns descriptions and comments as ADF, never a string)."""
    if not isinstance(node, dict):
        return ""
    t = node.get("type")
    if t == "text":
        return node.get("text", "")
    if t == "hardBreak":
        return "\n"
    kids = "".join(adf_text(c) for c in node.get("content") or [])
    if t == "listItem":
        return "- " + kids
    if t in ("paragraph", "heading", "codeBlock", "blockquote", "bulletList", "orderedList", "table", "rule"):
        return kids + "\n"
    return kids


# -- args ----------------------------------------------------------------------------------------------
def opts(args, flags=()):
    """Split args into positionals and --key value options; names in `flags` take no value."""
    pos, o, rest = [], {}, list(args)
    while rest:
        a = rest.pop(0)
        if a.startswith("--"):
            k = a[2:]
            o[k] = True if k in flags else (rest.pop(0) if rest else "")
        else:
            pos.append(a)
    return pos, o


def text_opt(o, inline_key, file_key):
    if file_key in o:
        with open(o[file_key], encoding="utf-8") as f:
            return f.read()
    return o.get(inline_key)


# -- commands ------------------------------------------------------------------------------------------
def cmd_whoami(a):
    d = api("GET", "/rest/api/3/myself")
    print(f"site    : {_site()}")
    print(f"account : {d['displayName']} ({d.get('emailAddress', 'email hidden')})")
    print(f"project : {project()}   board: {os.environ.get('TT_JIRA_BOARD_ID', '(not set)')}")


def cmd_show(a):
    pos, o = opts(a, flags=("comments",))
    if not pos:
        sys.exit("usage: show <KEY> [--comments]")
    key = pos[0].upper()
    d = api("GET", f"/rest/api/3/issue/{key}?fields=summary,status,priority,assignee,parent,labels,issuetype,description")
    f = d["fields"]
    print(f"{d['key']}  {f['summary']}")
    print(f"  type/status : {f['issuetype']['name']} / {f['status']['name']}")
    print(f"  priority    : {(f.get('priority') or {}).get('name', '-')}")
    print(f"  assignee    : {(f.get('assignee') or {}).get('displayName', 'unassigned')}")
    print(f"  parent      : {(f.get('parent') or {}).get('key', '-')}")
    print(f"  labels      : {', '.join(f.get('labels') or []) or '-'}")
    body = adf_text(f.get("description") or {}).strip()
    print("\n" + (body or "  (no description)"))
    if o.get("comments"):
        for c in api("GET", f"/rest/api/3/issue/{key}/comment?orderBy=created")["comments"]:
            print(f"\n--- {(c.get('author') or {}).get('displayName', '?')}  {(c.get('created') or '')[:16]} ---")
            print(adf_text(c.get("body") or {}).strip())


def cmd_search(a):
    pos, o = opts(a)
    if not pos:
        sys.exit("usage: search '<JQL>' [--max N]")
    q = urllib.parse.urlencode({"jql": pos[0], "maxResults": o.get("max", "50"), "fields": "summary,status,priority"})
    for i in api("GET", f"/rest/api/3/search/jql?{q}").get("issues", []):
        f = i["fields"]
        print(f"{i['key']:<11} {f['status']['name']:<12} {(f.get('priority') or {}).get('name', '-'):<8} {f['summary'][:80]}")


def cmd_create(a):
    pos, o = opts(a)
    if len(pos) < 2:
        sys.exit("usage: create <Type> <Summary> [--desc MD | --desc-file F] [--labels a,b] [--priority P] [--parent KEY]")
    fields = {"project": {"key": project()}, "issuetype": {"name": pos[0]}, "summary": pos[1]}
    desc = text_opt(o, "desc", "desc-file")
    if desc:
        fields["description"] = md_to_adf(desc)
    if o.get("labels"):
        fields["labels"] = [x for x in o["labels"].split(",") if x]
    if o.get("priority"):
        fields["priority"] = {"name": o["priority"]}
    if o.get("parent"):
        fields["parent"] = {"key": o["parent"].upper()}
    res = api("POST", "/rest/api/3/issue", {"fields": fields})
    print(f"{res['key']}  created  {_site()}/browse/{res['key']}")


def cmd_edit(a):
    pos, o = opts(a)
    if not pos:
        sys.exit("usage: edit <KEY> [--summary S] [--priority P] [--labels a,b] [--add-labels a,b] [--desc MD | --desc-file F]")
    key, fields, update = pos[0].upper(), {}, {}
    if o.get("summary"):
        fields["summary"] = o["summary"]
    if o.get("priority"):
        fields["priority"] = {"name": o["priority"]}
    if "labels" in o:
        fields["labels"] = [x for x in o["labels"].split(",") if x]
    if o.get("add-labels"):
        update["labels"] = [{"add": x} for x in o["add-labels"].split(",") if x]
    desc = text_opt(o, "desc", "desc-file")
    if desc:
        fields["description"] = md_to_adf(desc)
    if not fields and not update:
        sys.exit("jira: nothing to change")
    api("PUT", f"/rest/api/3/issue/{key}", {"fields": fields, "update": update})
    print(f"{key} updated")


def cmd_comment(a):
    pos, o = opts(a)
    text = text_opt(o, "text", "file") or " ".join(pos[1:])
    if not pos or not text:
        sys.exit("usage: comment <KEY> <MARKDOWN TEXT> | comment <KEY> --file F")
    api("POST", f"/rest/api/3/issue/{pos[0].upper()}/comment", {"body": md_to_adf(text)})
    print(f"commented on {pos[0].upper()}")


def cmd_transition(a):
    if len(a) < 2:
        sys.exit("usage: transition <KEY> <STATUS NAME>   (e.g. \"In Progress\", \"In Review\", Done)")
    key, want = a[0].upper(), a[1].lower()
    ts = api("GET", f"/rest/api/3/issue/{key}/transitions")["transitions"]
    match = next((t for t in ts if t["to"]["name"].lower() == want or t["name"].lower() == want), None)
    if not match:
        sys.exit(f"jira: no transition to {a[1]!r} on {key}. Available: {', '.join(t['to']['name'] for t in ts)}")
    api("POST", f"/rest/api/3/issue/{key}/transitions", {"transition": {"id": match["id"]}})
    print(f"{key} -> {match['to']['name']}")


def cmd_link(a):
    if len(a) < 3:
        sys.exit("usage: link <FROM_KEY> <LINK TYPE, e.g. Relates|Blocks> <TO_KEY>")
    api("POST", "/rest/api/3/issueLink",
        {"type": {"name": a[1]}, "inwardIssue": {"key": a[2].upper()}, "outwardIssue": {"key": a[0].upper()}})
    print(f"{a[0].upper()} {a[1]} {a[2].upper()}")


def cmd_boards(a):
    for b in api("GET", f"/rest/agile/1.0/board?projectKeyOrId={project()}").get("values", []):
        print(f"{b['id']:<6} {b['type']:<7} {b['name']}")


def _board():
    b = os.environ.get("TT_JIRA_BOARD_ID")
    if not b:
        sys.exit("jira: set TT_JIRA_BOARD_ID (see `boards`)")
    return b


def cmd_sprints(a):
    for s in api("GET", f"/rest/agile/1.0/board/{_board()}/sprint?maxResults=50").get("values", []):
        print(f"{s['id']:<6} {s['state']:<7} {s['name']!r:<30} {(s.get('startDate') or '-')[:10]} -> {(s.get('endDate') or '-')[:10]}")


def cmd_sprint_add(a):
    if len(a) < 2:
        sys.exit("usage: sprint-add <SPRINT_ID> <KEY...>")
    keys = [k.upper() for k in a[1:]]
    api("POST", f"/rest/agile/1.0/sprint/{a[0]}/issue", {"issues": keys})
    print(f"moved into sprint {a[0]}: {', '.join(keys)}")


def cmd_md(a):
    """Print the ADF a Markdown file would be sent as -- check formatting without touching Jira."""
    if not a:
        sys.exit("usage: md <FILE>")
    with open(a[0], encoding="utf-8") as f:
        print(json.dumps(md_to_adf(f.read()), indent=2))


COMMANDS = {
    "whoami": cmd_whoami, "show": cmd_show, "search": cmd_search, "create": cmd_create, "edit": cmd_edit,
    "comment": cmd_comment, "transition": cmd_transition, "link": cmd_link, "boards": cmd_boards,
    "sprints": cmd_sprints, "sprint-add": cmd_sprint_add, "md": cmd_md,
}
OFFLINE = {"md"}

if __name__ == "__main__":
    if len(sys.argv) < 2 or sys.argv[1] in ("-h", "--help", "help"):
        print(__doc__)
        print("commands:\n  " + "\n  ".join(sorted(COMMANDS)))
        sys.exit(0)
    cmd = sys.argv[1]
    if cmd not in COMMANDS:
        sys.exit(f"jira: unknown command {cmd!r}. Try --help.")
    if cmd not in OFFLINE:
        _load_env()
    COMMANDS[cmd](sys.argv[2:])
