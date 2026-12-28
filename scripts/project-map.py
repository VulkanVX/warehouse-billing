"""Refresh the demo's folder map after staging any new paths. No dependencies."""
import argparse
import json
import subprocess
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parents[1]
DEMO = ROOT / "demo/index.html"


def git(*args, stdin=None):
    raw = subprocess.check_output(["git", *args], cwd=ROOT, input=stdin)
    return raw.decode("utf-8").split("\0")[:-1]


def inventory():
    files = [PurePosixPath(p) for p in git("ls-files", "-z")]
    paths = sorted({str(q) for p in files for q in (p, *p.parents) if q.name})
    # Git omits a whole subtree when export-ignore is set on its directory.
    attrs = git("check-attr", "-z", "--stdin", "export-ignore",
                stdin=("\0".join(paths) + "\0").encode())
    excluded = {PurePosixPath(path) for path, _, value in zip(*[iter(attrs)] * 3)
                if value == "set"}
    rows = []
    for path in files:
        if not (ROOT / path).is_file():
            raise SystemExit(f"Stage the removal of {path} before refreshing the map.")
        lines = len((ROOT / path).read_bytes().splitlines())
        source_only = any(q in excluded for q in (path, *path.parents))
        rows.append([str(path), lines, int(source_only)])
    return rows


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true", help="fail if the embedded map is stale")
    args = parser.parse_args()
    markup = DEMO.read_bytes().decode("utf-8")
    tag = '<script type="application/json" id="project-files">'
    start = markup.index(tag) + len(tag)
    end = markup.index("</script>", start)
    # One line keeps the demo's own count independent of the number of records.
    data = json.dumps(inventory(), ensure_ascii=True, separators=(",", ":")).replace("<", r"\u003c")
    if data == markup[start:end]:
        return
    if args.check:
        raise SystemExit("Project map is stale. Run python3 scripts/project-map.py and stage demo/index.html.")
    DEMO.write_bytes((markup[:start] + data + markup[end:]).encode("utf-8"))


if __name__ == "__main__":
    main()
