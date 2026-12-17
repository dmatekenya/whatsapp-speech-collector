-- ================
-- INCLUDED CONTENT
-- ================
-- A page can assemble other pages with the include shortcode, which pastes their
-- Markdown in unchanged. Wrap each include in a div that names its source:
--
--   ::: {.included source="speech-recordings/targets.md" shift="1"}
--   {{< include speech-recordings/targets.md >}}
--   :::
--
-- For the content of that div, this filter:
--   1. moves headings down by `shift` levels, so an included page title sits below
--      the title of the page it is included in;
--   2. rewrites relative links and images, written for the source file's folder, so
--      they work from the including page;
--   3. points links to a heading of the same file (#heading) at the source page, so
--      they can't land on a heading of the same name from another included page.
-- The div itself is then removed; headings inside a div are left out of the page's
-- table of contents.

-- =====
-- PATHS
-- =====
local function is_relative(target)
  return target ~= "" and not target:match("^%a[%w+.-]*:") and not target:match("^/")
end

-- "speech-recordings/../privacy.md" -> "privacy.md"
local function collapse(path)
  local parts = {}
  for part in path:gmatch("[^/]+") do
    if part == ".." and #parts > 0 and parts[#parts] ~= ".." then
      table.remove(parts)
    elseif part ~= "." then
      table.insert(parts, part)
    end
  end
  return table.concat(parts, "/")
end

local function from_including_page(target, source)
  if target:match("^#") then
    return source .. target
  end
  if not is_relative(target) then
    return target
  end
  local folder = source:match("^(.*/)") or ""
  local path, fragment = target:match("^([^#]*)(.*)$")
  return collapse(folder .. path) .. fragment
end

-- ======
-- FILTER
-- ======
function Div(div)
  if not div.classes:includes("included") then
    return nil
  end
  local source = div.attributes["source"]
  local shift = tonumber(div.attributes["shift"])
  if not source or not shift then
    error('an .included div needs source="<file>.md" and shift="<levels>"')
  end
  return div:walk({
    Header = function(header)
      header.level = header.level + shift
      return header
    end,
    Link = function(link)
      link.target = from_including_page(link.target, source)
      return link
    end,
    Image = function(image)
      image.src = from_including_page(image.src, source)
      return image
    end,
  }).content
end
