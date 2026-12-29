# Editing and Publishing This Book

## Organization and ownership

Each component owns its methodology, manual, targets where relevant, and a separate QA file. The overall methodology uses Quarto include shortcodes to assemble the authoritative Markdown sources. Edit those sources; do not paste independent copies into the combined page.

Missing source documents are marked as stubs. When incorporating a Google Docs export, record its source URL, owner, version and conversion date. Review Markdown tables, links and lists after conversion. The contributor Word original is retained in `speech-recordings/sources/`; the Markdown is the book's working copy.

The repository-only decision log (`docs/decisions.md`) records changes in methods and is excluded from the published book. Historical platform plans remain reference material, not current specifications. Old document paths retain short forwarding pages for repository readers.

## Local checks

The site is a [Quarto](https://quarto.org) website project in `docs/`. Building it needs Quarto and Python 3, but neither application dependencies nor database access. Install Quarto once, ideally the version pinned in `.github/workflows/gh-pages.yml`:

```bash
brew install --cask quarto
```

Preview while editing (opens a browser and reloads when a file is saved):

```bash
quarto preview docs
```

Run the strict build before pushing. It writes the site to `docs/_site/`:

```bash
./scripts/build_docs.sh
```

The strict build fails on any Quarto warning, broken internal link or `#anchor`, repeated heading ID, or page missing from the navigation.

GitHub Pages serves a static site: there is no login or runtime connection to the collection database.

## Adding a page

Create the page as a `.md` file in its topic folder, starting with a single `#` heading, which becomes its title. Use the `.md` extension, like every other page. Then add it to `docs/_quarto.yml` in two places:

1. `project: render:`, the list of published pages;
2. `website: sidebar: contents:`, under its part, in reading order.

To nest pages below a page, write the parent as a section:

```yaml
- section: platform/supervision.md
  contents:
    - platform/supervision-study-contract.md
```

Only listed pages are published.

## Automatic checks and publication

The GitHub Actions documentation workflow builds on pull requests, pushes to `main`, and manual dispatch. It installs a pinned Quarto version and runs `scripts/build_docs.sh`, so a warning or broken link fails the build. Pull requests validate the book without deploying it. Successful builds on `main` upload the HTML and deploy through GitHub Pages, using the official Pages artifact and deployment actions.

One-time repository setup: under **Settings → Pages → Build and deployment**, select **GitHub Actions**. Ensure Actions can run and the `github-pages` environment permits deployments from `main`. Repository administrators can require the documentation build check in branch protection.

The published address is <https://dmatekenya.github.io/whatsapp-speech-collector/>. Publication starts only after the changes are reviewed and pushed to `main`; local edits do not publish anything.

## Editing checks

The local pre-commit documentation hook runs `scripts/build_docs.sh` when docs change, using the Quarto installed on your machine. Install pre-commit and run `pre-commit install` once; use `pre-commit run documentation-book --all-files` to check manually. CI runs the same strict build independently.

## Links, includes and diagrams

- **Links to pages:** use the path to the `.md` file, relative to the page you are writing, such as `[targets](../speech-recordings/targets.md)`. These links also work on GitHub.
- **Links to headings:** give the heading an ID, `## Staging {#staging}`, and link to `release-checklist.md#staging`, or `#staging` on the same page.
- **Includes:** wrap each include in a block that names the source file and how many levels to move its headings down:

  ```markdown
  ::: {.included source="speech-recordings/targets.md" shift="1"}
  {{{< include speech-recordings/targets.md >}}}
  :::
  ```

  The filter `docs/_filters/included-content.lua` moves the headings and adjusts relative links, so the same text works standalone and when included.
- **Diagrams:** use a plain `mermaid` code block, not a `{mermaid}` cell, which Quarto only accepts in `.qmd` files.
