// The one check for "where to land after signing in" (?next=, the
// postLoginNext hand-off from OAuthContinue, anything else that redirects
// after auth). Only a same-origin, path-absolute value comes back; anything
// else is null, meaning "use the default landing".
//
// A prefix check alone is not enough: browsers strip tabs/newlines from URLs
// and read a backslash as a slash, so "/\t/evil.com" or "/\evil.com" pass a
// startsWith('/') && !startsWith('//') test and still navigate off-site.
export function safeNext(value) {
  if (typeof value !== 'string' || value === '' || value.length > 2048) return null
  // Control characters (incl. tab, CR, LF, DEL) and backslashes: refuse.
  // eslint-disable-next-line no-control-regex
  if (/[\u0000-\u001f\u007f\\]/.test(value)) return null
  if (!value.startsWith('/') || value.startsWith('//')) return null

  let url
  try {
    const origin = window.location.origin
    url = new URL(value, origin)
    if (url.origin !== origin) return null
  } catch {
    return null
  }

  // Dot segments can collapse into "//host" once resolved ("/.//evil").
  if (url.pathname.startsWith('//')) return null

  return `${url.pathname}${url.search}${url.hash}`
}
