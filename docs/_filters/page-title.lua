-- ==========
-- PAGE TITLE
-- ==========
-- Pages have no YAML title, only a first heading, and Quarto would otherwise name the
-- browser tab after the file ("methodology"). This uses the heading instead.

function Pandoc(doc)
  for _, block in ipairs(doc.blocks) do
    if block.t == "Header" and block.level == 1 then
      doc.meta.pagetitle = pandoc.utils.stringify(block.content)
      return doc
    end
  end
end
