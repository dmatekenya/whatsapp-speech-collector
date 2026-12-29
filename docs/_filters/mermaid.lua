-- ================
-- MERMAID DIAGRAMS
-- ================
-- Quarto only runs its own {mermaid} cells in .qmd files, and the pages here stay .md so
-- their addresses don't change. Diagrams are therefore plain ```mermaid code blocks (which
-- GitHub also renders), and this filter draws them with the copy of Mermaid that ships
-- with Quarto. Mermaid draws every <pre class="mermaid"> when the page loads.

local function escape_html(text)
  return (text:gsub("&", "&amp;"):gsub("<", "&lt;"):gsub(">", "&gt;"))
end

function CodeBlock(block)
  if not block.classes:includes("mermaid") or not quarto.doc.is_format("html") then
    return nil
  end
  local share = os.getenv("QUARTO_SHARE_PATH")
  if not share then
    error("QUARTO_SHARE_PATH is not set; can't find the Mermaid library")
  end
  quarto.doc.add_html_dependency({
    name = "mermaid",
    scripts = {
      { name = "mermaid.min.js", path = share .. "/formats/html/mermaid/mermaid.min.js" },
    },
  })
  return pandoc.RawBlock("html", '<pre class="mermaid">\n' .. escape_html(block.text) .. "\n</pre>")
end
