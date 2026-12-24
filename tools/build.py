#!/usr/bin/env python3
"""Build and validate identical runtime payloads for both WordPress install modes."""

from hashlib import sha256
from pathlib import Path
import re
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
DIST = ROOT / "dist"
SLUG = "wp-agent-readiness"
MAIN = SLUG + ".php"
LOADER = "packaging/mu-loader.php"
VERSION_PATTERN = re.compile(r"^ \* Version: (\d+\.\d+\.\d+)$", re.M)
# Keep this list explicit. No local builds, test fixtures or dependencies ship.
RUNTIME = (
    MAIN, "LICENSE", "readme.txt", "assets/search.js", "assets/setup.js", "assets/setup.css",
    "src/ArchiveAgent.php", "src/Documents.php", "src/Homepage.php", "src/Plugin.php",
    "src/Router.php", "src/Search.php", "src/Settings.php", "src/Site.php", "src/Setup.php",
    f"languages/{SLUG}.pot", f"languages/{SLUG}-nl_NL.po", f"languages/{SLUG}-nl_NL.mo",
)


def release_version():
    """Reject inconsistent headers and unexpected release tag names."""
    source = (ROOT / MAIN).read_text(encoding="utf-8")
    version, = VERSION_PATTERN.findall(source)
    if f"define( 'WP_AGENT_READINESS_VERSION', '{version}' );" not in source:
        raise ValueError("Bootstrap version mismatch")
    if VERSION_PATTERN.findall((ROOT / LOADER).read_text()) != [version]:
        raise ValueError("MU loader version mismatch")
    if f"Stable tag: {version}\n" not in (ROOT / "readme.txt").read_text():
        raise ValueError("Readme version mismatch")
    if f"## [{version}] " not in (ROOT / "CHANGELOG.md").read_text():
        raise ValueError("Missing versioned changelog entry")
    return version


def payload(mu):
    """Refuse symlinks, missing files and implicit additions to the runtime."""
    files = {f"{SLUG}/{path}": path for path in RUNTIME}
    if mu:
        files[f"{SLUG}-loader.php"] = LOADER
    for folder in ("src", "assets", "languages"):
        actual = {p.relative_to(ROOT).as_posix() for p in (ROOT / folder).rglob("*")
                  if p.is_file() and not p.name.startswith(".")}
        if actual != {p for p in RUNTIME if p.startswith(folder + "/")}:
            raise ValueError(f"Review the release manifest for {folder}")
    contents = {}
    for dest, path in sorted(files.items()):
        source = ROOT / path
        if source.resolve(strict=True) != source or not source.is_file() or source.stat().st_size == 0:
            raise ValueError(f"Unsafe or empty release file {path}")
        contents[dest] = source.read_bytes()
    return contents


def build():
    """Return file names and SHA-256 digests after checking every archived byte."""
    version = release_version()
    DIST.mkdir(exist_ok=True)
    digests = []
    for mu in (False, True):
        dest = DIST / f"{SLUG}-{version}{'-mu' if mu else ''}.zip"
        entries = payload(mu)
        # Stored ZIPs are byte-reproducible across zlib versions and host systems.
        with zipfile.ZipFile(dest, "w", compression=zipfile.ZIP_STORED) as archive:
            for name, data in entries.items():
                entry = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
                entry.create_system = 3
                entry.external_attr = 0o100644 << 16
                archive.writestr(entry, data)
        with zipfile.ZipFile(dest) as archive:
            if archive.testzip() is not None or archive.namelist() != list(entries):
                raise ValueError(f"Unexpected archive contents for {dest.name}")
            for name, data in entries.items():
                if archive.read(name) != data:
                    raise ValueError(f"Byte mismatch for {name}")
        digests.append(f"{sha256(dest.read_bytes()).hexdigest()}  {dest.name}\n")
    (DIST / "SHA256SUMS").write_bytes("".join(digests).encode("ascii"))
    return digests


if __name__ == "__main__":
    if sys.argv[1:] == ["--version"]:
        print(release_version())
    elif len(sys.argv) == 1:
        print("".join(build()), end="")
    else:
        sys.exit("Usage: python3 tools/build.py [--version]")
