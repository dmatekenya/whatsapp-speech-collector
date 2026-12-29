"""Check the rendered documentation site: internal links, anchors, ids and navigation.

Run by scripts/build_docs.sh after rendering, with the project description on stdin:

    quarto inspect docs | python3 scripts/check_docs_site.py docs

Standard library only, so it runs in CI and pre-commit without installing anything.
"""

import json
import sys
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import unquote, urljoin, urlsplit

LINK_ATTRIBUTES = {"href", "src"}

# =====
# PAGES
# =====


class Page(HTMLParser):
    """Collects the ids and links of one HTML page."""

    def __init__(self, html: str) -> None:
        super().__init__()
        self.ids: set[str] = set()
        self.repeated_ids: set[str] = set()
        self.links: set[str] = set()
        self.feed(html)
        self.close()

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        """Record the id and link attributes of a tag."""
        for name, value in attrs:
            if not value:
                continue
            if name == "id":
                if value in self.ids:
                    self.repeated_ids.add(value)
                self.ids.add(value)
            elif name in LINK_ATTRIBUTES:
                self.links.add(value)


def check_pages(site: Path, site_url: str) -> list[str]:
    """Return a problem for every broken internal link or anchor and every repeated id."""
    pages = {
        path.relative_to(site).as_posix(): Page(path.read_text(encoding="utf-8"))
        for path in sorted(site.rglob("*.html"))
        if "site_libs" not in path.relative_to(site).parts
    }
    files = {
        path.relative_to(site).as_posix() for path in site.rglob("*") if path.is_file()
    }
    base = site_url.rstrip("/") + "/"
    problems = []
    for name, page in pages.items():
        problems += [
            f"{name}: id used more than once: {i}" for i in sorted(page.repeated_ids)
        ]
        for link in sorted(page.links):
            # Resolving against the published address also covers absolute links to the site.
            url = urlsplit(urljoin(base + name, link))
            full = f"{url.scheme}://{url.netloc}{url.path}"
            if url.netloc != urlsplit(base).netloc:
                continue
            if not full.startswith(base):
                problems.append(f"{name}: link leaves the site folder: {link}")
                continue
            target = unquote(full.removeprefix(base))
            if target == "" or target.endswith("/"):
                target += "index.html"
            fragment = unquote(url.fragment)
            if target not in files:
                problems.append(f"{name}: broken link: {link}")
            elif fragment and target in pages and fragment not in pages[target].ids:
                problems.append(f"{name}: no such anchor: {link}")
    return problems


# ==========
# NAVIGATION
# ==========


def sidebar_pages(items: list) -> list[str]:
    """Return the source pages listed in the sidebar, in order."""
    pages: list[str] = []
    for item in items:
        if isinstance(item, str):
            pages.append(item)
            continue
        own = item.get("href") or item.get("file") or item.get("section") or ""
        if own.endswith(".md"):
            pages.append(own)
        pages += sidebar_pages(item.get("contents") or [])
    return pages


def check_navigation(config: dict, site: Path) -> list[str]:
    """Return a problem for every page missing from the render list, sidebar or output."""
    rendered = config["project"]["render"]
    listed = sidebar_pages(config["website"]["sidebar"]["contents"])
    problems = [
        f"_quarto.yml: rendered but not in the sidebar: {p}"
        for p in rendered
        if p not in listed
    ]
    problems += [
        f"_quarto.yml: in the sidebar but not rendered: {p}"
        for p in listed
        if p not in rendered
    ]
    problems += [
        f"_quarto.yml: page was not built: {p}"
        for p in rendered
        if not (site / p).with_suffix(".html").is_file()
    ]
    return problems


# ====
# MAIN
# ====


def main() -> int:
    """Check the site of the project folder given on the command line."""
    docs = Path(sys.argv[1])
    config = json.load(sys.stdin)["config"]
    site = docs / config["project"]["output-dir"]
    problems = check_navigation(config, site) + check_pages(
        site, config["website"]["site-url"]
    )
    for problem in problems:
        print(problem, file=sys.stderr)
    if problems:
        print(
            f"Documentation check failed: {len(problems)} problem(s).", file=sys.stderr
        )
        return 1
    print("Documentation check passed: links, anchors and navigation are fine.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
