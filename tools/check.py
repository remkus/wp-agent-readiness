#!/usr/bin/env python3
"""Run the offline release checks that do not need a WordPress database."""

from pathlib import Path
import re
import subprocess
from urllib.parse import unquote

from build import ROOT, build


def main():
    """Lint PHP, check repository links and verify release reproducibility."""
    php = [ROOT / "wp-agent-readiness.php"]
    for folder in ("src", "tests", "packaging", "examples"):
        php.extend(sorted((ROOT / folder).rglob("*.php")))
    for path in php:
        subprocess.run(["php", "-l", str(path)], check=True, stdout=subprocess.DEVNULL)
    subprocess.run(["php", "tests/docblocks.php"], cwd=ROOT, check=True)
    for path in [*ROOT.glob("*.md"), *(ROOT / "docs").rglob("*.md")]:
        for link in re.findall(r"\]\(([^)]+)\)", path.read_text(encoding="utf-8")):
            link = link.strip("<>")
            if link.startswith(("https://", "#", "mailto:")):
                continue
            target = (path.parent / unquote(link.split("#")[0])).resolve()
            if not target.is_relative_to(ROOT) or not target.exists():
                raise ValueError(f"Broken local link in {path.name} to {link}")
    if build() != build():
        raise ValueError("Two consecutive builds produced different checksums")
    print(f"Passed PHP lint for {len(php)} files, local links and two reproducible ZIP builds.")


if __name__ == "__main__":
    main()
