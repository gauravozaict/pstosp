import { withEmbeddedParams } from './embeddedParams'

export function redirectToShopifyAuth(app, url) {
  if (!url) {
    return false
  }

  // App Bridge v4 standard remote redirect
  if (typeof window !== 'undefined' && window.shopify) {
    window.open(withEmbeddedParams(url), '_top')
    return true
  }

  if (typeof window !== 'undefined') {
    window.open(withEmbeddedParams(url), '_top')
    return true
  }

  return false
}
