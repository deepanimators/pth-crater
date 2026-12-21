// Minimal allow-list HTML sanitiser for release notes coming from the marketplace.
// The server already strips raw HTML from markdown; this is defence in depth in the browser.
const ALLOWED = new Set([
  'P', 'BR', 'UL', 'OL', 'LI', 'STRONG', 'B', 'EM', 'I', 'CODE', 'PRE',
  'H1', 'H2', 'H3', 'H4', 'BLOCKQUOTE', 'HR', 'A', 'SPAN', 'DEL',
])

function clean(node, doc) {
  Array.from(node.childNodes).forEach((child) => {
    if (child.nodeType === 8) {
      node.removeChild(child)
      return
    }

    if (child.nodeType !== 1) return

    if (!ALLOWED.has(child.tagName)) {
      // keep the text of unknown elements, drop the element (and anything dangerous inside it)
      const dangerous = ['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'MATH', 'LINK', 'META', 'FORM']
      if (dangerous.includes(child.tagName)) {
        node.removeChild(child)
      } else {
        clean(child, doc)
        while (child.firstChild) node.insertBefore(child.firstChild, child)
        node.removeChild(child)
      }
      return
    }

    Array.from(child.attributes).forEach((attr) => {
      const name = attr.name.toLowerCase()
      if (child.tagName === 'A' && name === 'href') return
      child.removeAttribute(attr.name)
    })

    if (child.tagName === 'A') {
      const href = (child.getAttribute('href') || '').trim()
      if (!/^https?:\/\//i.test(href)) {
        child.removeAttribute('href')
      } else {
        child.setAttribute('target', '_blank')
        child.setAttribute('rel', 'noopener noreferrer nofollow')
      }
    }

    clean(child, doc)
  })
}

export function sanitizeHtml(html) {
  if (!html || typeof window === 'undefined' || !window.DOMParser) return ''
  const doc = new window.DOMParser().parseFromString(`<body>${html}</body>`, 'text/html')
  clean(doc.body, doc)
  return doc.body.innerHTML
}
