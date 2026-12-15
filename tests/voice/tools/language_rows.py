"""Builds tests/voice/language_rows.tsv, the table test_the_language_rows checks, from the reviews'
probes, and fails on a regression.

A probe is a Python file with a list literal of (call, said, Whisper's language, wanted) tuples
assigned to `rows` or `new`; "x?" wants either. It is read with ast, never run. Each row is
answered the way Call.answer() does (language_asked below LANGUAGE_WORDS words,
language_requested or Whisper's language from there) by the new call.py and by older ones, and
labelled:

- "": the new result is the wanted one;
- "either": the probe wants either; the new result is pinned;
- "accepted C-19: wants X": a trade-off the reviews accepted;
- "by design: wants X": the name alone, which switches when Whisper heard it in that language;
- "known false switch (as <old>)": it switches where it should keep the language, as every older
  version did;
- "miss: wants X": a request no version follows;
- REGR: an older version was right and the new one is not; the table is not written, exit 1.

Rows already in the table that no probe has (added by hand) are kept as they are. The keys' count
and hash, printed at the end, go into test_the_language_rows, so that a lost row fails too.

    python3 tests/voice/tools/language_rows.py --new voice/exapp --old 1.4.2=../v142/voice/exapp \\
        --old main=../main/voice/exapp r11=probe_lang5.py r12=probe_lang6.py ...
"""
import argparse
import ast
import hashlib
import importlib.util
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
TABLE = os.path.join(HERE, "..", "language_rows.tsv")
ACCEPTED = {("en", "No, German.", "en"): "C-19", ("en", "No, Polish.", "en"): "C-19", ("en", "No. German.", "en"): "C-19"}
HEADER = """# The call's language after one utterance (test_the_language_rows), one row each: call, said,
# Whisper's language, the call's language after, why, review. Built by tools/language_rows.py
# from the reviews' probes (see there for the labels); rows without a probe were added by hand.
# A row changes only when a known miss or false switch is fixed; new cases go in as new rows.
"""


def load(path, name):
    """call.py of a voice/exapp directory, as a module."""
    spec = importlib.util.spec_from_file_location(name, os.path.join(path, "call.py"))
    module = importlib.util.module_from_spec(spec)
    sys.path.insert(0, path)
    spec.loader.exec_module(module)
    sys.path.pop(0)
    return module


def probe_rows(path):
    """The (call, said, found, wanted) tuples of a probe file's `rows` and `new` lists."""
    rows = []
    for node in ast.walk(ast.parse(open(path, encoding="utf-8").read())):
        if isinstance(node, ast.Assign) and isinstance(node.value, ast.List) and any(
                isinstance(target, ast.Name) and target.id in ("rows", "new") for target in node.targets):
            rows += [tuple(row) for row in ast.literal_eval(node.value) if len(row) == 4]
    return rows


def after(module, language, text, found):
    """The call's language after the utterance, as Call.answer() decides it."""
    if len(module.collapsed(module.words(text))) < module.LANGUAGE_WORDS:
        return module.language_asked(text, found) or language
    return getattr(module, "language_requested", lambda text: None)(text) or found


def keys_hash(keys):
    """The hash test_the_language_rows pins: of the sorted (call, said, found) keys."""
    return hashlib.sha256("\n".join("\t".join(key) for key in sorted(keys)).encode()).hexdigest()[:16]


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--new", required=True, help="voice/exapp of the version under test")
    parser.add_argument("--old", action="append", default=[], help="name=voice/exapp of an older version")
    parser.add_argument("--table", default=TABLE)
    parser.add_argument("probes", nargs="+", help="review=probe.py")
    args = parser.parse_args()
    new = load(args.new, "call_new")
    olds = [(name, load(path, "call_" + name.replace(".", "_"))) for name, path in (old.split("=", 1) for old in args.old)]
    existing = {}
    if os.path.exists(args.table):
        for line in open(args.table, encoding="utf-8"):
            if line.strip() and not line.startswith("#"):
                fields = line.rstrip("\n").split("\t")
                existing[tuple(fields[:3])] = fields
    lines, regressions, seen = [], [], set()
    for review, path in (probe.split("=", 1) for probe in args.probes):
        for language, text, found, wanted in probe_rows(path):
            key = (language, text, found)
            if key in seen:
                continue
            seen.add(key)
            now, want = after(new, language, text, found), wanted.rstrip("?")
            old = [name for name, module in olds if after(module, language, text, found) == want]
            if wanted.endswith("?"):
                why = "either"
            elif now == want:
                why = ""
            elif key in ACCEPTED:
                why = "accepted %s: wants %s" % (ACCEPTED[key], want)
            elif old:
                regressions.append((key, wanted, now, old))
                continue
            elif want == language and len(new.collapsed(new.words(text))) == 1:
                why = "by design: wants %s" % want
            elif want == language:
                why = "known false switch (as %s)" % ", ".join(name for name, _ in olds)
            else:
                why = "miss: wants %s" % want
            lines.append([language, text, found, now, why, review])
    lines += [fields for key, fields in existing.items() if key not in seen]
    for fields in lines:
        key = tuple(fields[:3])
        if key in existing and existing[key][3] != fields[3]:
            print("CHANGED", key, existing[key][3], "->", fields[3], fields[4])
    for key, wanted, now, old in regressions:
        print("REGR", key, "wants", wanted, "now", now, "right on", old)
    if regressions:
        sys.exit(1)
    with open(args.table, "w", encoding="utf-8") as table:
        table.write(HEADER + "".join("\t".join(fields) + "\n" for fields in lines))
    print("%d rows, hash %s" % (len(lines), keys_hash(tuple(fields[:3]) for fields in lines)))


if __name__ == "__main__":
    main()
