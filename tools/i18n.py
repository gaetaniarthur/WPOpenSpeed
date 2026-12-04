#!/usr/bin/env python3
"""WP Speed Open translations, with no dependency beyond Python 3.

    python tools/i18n.py            extract strings -> languages/wp-speed-open.pot, update every .po, compile .mo + .l10n.php
    python tools/i18n.py --check    exit 1 if a .po has untranslated or fuzzy strings (for CI)

Source strings are English, in __(), _e(), esc_html__(), esc_html_e(), esc_attr__(), esc_attr_e() with the
'wp-speed-open' text domain, plus the plugin header Name and Description. A "translators:" comment right above a call is
copied to the .pot.
"""
import json
import re
import struct
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PLUGIN = ROOT / "plugin" / "wp-speed-open"
LANG = PLUGIN / "languages"
DOMAIN = "wp-speed-open"
FUNCS = r"(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)"
CALL = re.compile(FUNCS + r"\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'" + DOMAIN + r"'\s*\)")
TRANSLATORS = re.compile(r"/\*\s*translators:(.*?)\*/", re.S)


def php_unescape(s):
    return s.replace("\\'", "'").replace("\\\\", "\\")


def extract():
    found = {}  # msgid -> (refs, comment)
    for f in sorted(PLUGIN.rglob("*.php")):
        text = f.read_text(encoding="utf-8")
        rel = f.relative_to(PLUGIN).as_posix()
        if f.name == "wp-speed-open.php":
            for key in ("Plugin Name", "Description"):
                m = re.search(r"^\s*\*\s*" + key + r":\s*(.+)$", text, re.M)
                if m:
                    found.setdefault(m.group(1).strip(), [[], ""])[0].append(f"{rel}:{text[:m.start()].count(chr(10)) + 1}")
        for m in CALL.finditer(text):
            msgid = php_unescape(m.group(1))
            line = text[:m.start()].count("\n") + 1
            before = text[max(0, m.start() - 300):m.start()]
            comments = TRANSLATORS.findall(before)
            entry = found.setdefault(msgid, [[], ""])
            entry[0].append(f"{rel}:{line}")
            if comments and not entry[1] and "translators:" in before[-200:]:
                entry[1] = "translators:" + comments[-1].strip()
    return found


def po_quote(s):
    s = s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n")
    return f'"{s}"'


def write_pot(found):
    out = ['msgid ""', 'msgstr ""', '"Project-Id-Version: WP Speed Open\\n"', '"MIME-Version: 1.0\\n"',
           '"Content-Type: text/plain; charset=UTF-8\\n"', '"Content-Transfer-Encoding: 8bit\\n"',
           f'"X-Domain: {DOMAIN}\\n"', ""]
    for msgid, (refs, comment) in found.items():
        if comment:
            out.append(f"#. {comment}")
        out.append("#: " + " ".join(refs))
        out += [f"msgid {po_quote(msgid)}", 'msgstr ""', ""]
    (LANG / f"{DOMAIN}.pot").write_text("\n".join(out), encoding="utf-8", newline="\n")


def read_po(path):
    entries, header = {}, ""
    if not path.exists():
        return entries, header
    cur, key, fuzzy = {}, None, False
    def flush():
        nonlocal cur, fuzzy, header
        if "msgid" in cur:
            if cur["msgid"] == "":
                header = cur.get("msgstr", "")
            else:
                entries[cur["msgid"]] = (cur.get("msgstr", ""), fuzzy)
        cur, fuzzy = {}, False
    for line in path.read_text(encoding="utf-8").splitlines() + [""]:
        if not line.strip():
            flush(); key = None; continue
        if line.startswith("#,") and "fuzzy" in line:
            fuzzy = True
        elif line.startswith("msgid "):
            key = "msgid"; cur[key] = json.loads(line[6:])
        elif line.startswith("msgstr "):
            key = "msgstr"; cur[key] = json.loads(line[7:])
        elif line.startswith('"') and key:
            cur[key] += json.loads(line)
    return entries, header


def write_po(path, found, old, lang):
    out = ['msgid ""', 'msgstr ""', '"Project-Id-Version: WP Speed Open\\n"', f'"Language: {lang}\\n"', '"MIME-Version: 1.0\\n"',
           '"Content-Type: text/plain; charset=UTF-8\\n"', '"Content-Transfer-Encoding: 8bit\\n"',
           '"Plural-Forms: nplurals=2; plural=(n > 1);\\n"', f'"X-Domain: {DOMAIN}\\n"', ""]
    for msgid, (refs, comment) in found.items():
        msgstr, fuzzy = old.get(msgid, ("", False))
        if comment:
            out.append(f"#. {comment}")
        out.append("#: " + " ".join(refs))
        if fuzzy:
            out.append("#, fuzzy")
        out += [f"msgid {po_quote(msgid)}", f"msgstr {po_quote(msgstr)}", ""]
    gone = [k for k in old if k not in found]
    for k in gone:
        out += [f"#~ msgid {po_quote(k)}", f"#~ msgstr {po_quote(old[k][0])}", ""]
    path.write_text("\n".join(out), encoding="utf-8", newline="\n")


def compile_mo(path, entries, lang):
    pairs = sorted((k, v) for k, (v, fz) in entries.items() if v and not fz)
    header = (f"Project-Id-Version: WP Speed Open\nLanguage: {lang}\nMIME-Version: 1.0\n"
              "Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n"
              "Plural-Forms: nplurals=2; plural=(n > 1);\n")
    pairs = [("", header)] + pairs
    ids = b"".join(k.encode() + b"\0" for k, _ in pairs)
    strs = b"".join(v.encode() + b"\0" for _, v in pairs)
    n = len(pairs)
    o_ids, o_strs = 28, 28 + n * 8
    base_ids = 28 + n * 16
    base_strs = base_ids + len(ids)
    out = struct.pack("<7I", 0x950412de, 0, n, o_ids, o_strs, 0, 0)
    pos = 0
    for k, _ in pairs:
        out += struct.pack("<2I", len(k.encode()), base_ids + pos); pos += len(k.encode()) + 1
    pos = 0
    for _, v in pairs:
        out += struct.pack("<2I", len(v.encode()), base_strs + pos); pos += len(v.encode()) + 1
    path.write_bytes(out + ids + strs)


def php_str(s):
    return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"


def compile_l10n_php(path, entries, lang):
    msgs = ",".join(f"{php_str(k)}=>{php_str(v)}" for k, (v, fz) in sorted(entries.items()) if v and not fz)
    path.write_text("<?php\n// Generated by tools/i18n.py from the .po file. Do not edit.\nreturn ['domain'=>'wp-speed-open','plural-forms'=>'nplurals=2; plural=(n > 1);',"
                    f"'language'=>{php_str(lang)},'messages'=>[{msgs}]];\n", encoding="utf-8", newline="\n")


def main():
    found = extract()
    LANG.mkdir(parents=True, exist_ok=True)
    write_pot(found)
    problems = 0
    for po in sorted(LANG.glob(f"{DOMAIN}-*.po")):
        lang = po.stem[len(DOMAIN) + 1:]
        old, _ = read_po(po)
        write_po(po, found, old, lang)
        entries, _ = read_po(po)
        missing = [k for k in found if not entries.get(k, ("", False))[0] or entries[k][1]]
        problems += len(missing)
        compile_mo(po.with_suffix(".mo"), entries, lang)
        compile_l10n_php(LANG / f"{DOMAIN}-{lang}.l10n.php", entries, lang)
        print(f"{po.name}: {len(found) - len(missing)}/{len(found)} translated" + (f"; missing: {missing[:3]}" if missing else ""))
    print(f"{DOMAIN}.pot: {len(found)} strings")
    if "--check" in sys.argv and problems:
        sys.exit(1)


if __name__ == "__main__":
    main()
