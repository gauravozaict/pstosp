/**
 * Preserve shop + host query params required for embedded App Bridge after OAuth redirects.
 */
export function getEmbeddedParams() {
  const params = new URLSearchParams(window.location.search)
  return {
    shop: params.get('shop') || '',
    host: params.get('host') || '',
  }
}

export function withEmbeddedParams(url) {
  if (!url || typeof url !== 'string') {
    return url
  }

  const { shop, host } = getEmbeddedParams()
  let target

  try {
    target = url.includes('://') ? new URL(url) : new URL(url, window.location.origin)
  } catch {
    return url
  }

  if (shop && !target.searchParams.has('shop')) {
    target.searchParams.set('shop', shop)
  }
  if (host && !target.searchParams.has('host')) {
    target.searchParams.set('host', host)
  }

  return target.toString()
}
