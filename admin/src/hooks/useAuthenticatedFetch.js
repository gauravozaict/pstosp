import { useAppBridge } from '../shopify/appBridgeContext'
import { withEmbeddedParams } from '../shopify/embeddedParams'

export function useAuthenticatedFetch() {
  const app = useAppBridge()

  return async (uri, options = {}) => {
    const shopify = window.shopify || app
    let token = ''
    if (shopify && typeof shopify.idToken === 'function') {
      token = await shopify.idToken()
    } else {
      console.warn('Shopify App Bridge ID token retrieval not available.')
    }

    const url = withEmbeddedParams(uri)
    return fetch(url, {
      ...options,
      headers: {
        ...(options.headers || {}),
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
      },
    })
  }
}
