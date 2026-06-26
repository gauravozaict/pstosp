import { useAuthenticatedFetch } from '../hooks/useAuthenticatedFetch'
import { useAppBridge } from '../shopify/appBridgeContext'
import { redirectToShopifyAuth } from '../shopify/reauth'

async function parseJsonOrText(res) {
  const contentType = res.headers.get('content-type') || ''
  const isJson = contentType.includes('application/json')
  return isJson ? await res.json() : await res.text()
}

function handleAuthResponses(res, body, app) {
  if (res.status === 401 && body?.install_url) {
    redirectToShopifyAuth(app, body.install_url)
    return true
  }

  if (res.status === 403 && body?.reauth_url) {
    redirectToShopifyAuth(app, body.reauth_url)
    return true
  }

  return false
}

export function useApiClient() {
  const fetch = useAuthenticatedFetch()
  const app = useAppBridge()

  const request = async (path, options = {}) => {
    const res = await fetch(path, options)
    const body = await parseJsonOrText(res)

    if (handleAuthResponses(res, body, app)) {
      return
    }

    if (!res.ok) {
      const message = (body && body.message) || `Request failed: ${res.status}`
      const err = new Error(message)
      err.details = body
      throw err
    }

    return body
  }

  const downloadBlob = async (path, options = {}) => {
    const res = await fetch(path, options)

    if (res.status === 401 || res.status === 403) {
      const body = await parseJsonOrText(res)
      if (handleAuthResponses(res, body, app)) {
        return
      }
      const message = (body && body.message) || `Download failed: ${res.status}`
      const err = new Error(message)
      err.details = body
      throw err
    }

    if (!res.ok) {
      let message = `Download failed: ${res.status}`
      try {
        const body = await parseJsonOrText(res)
        if (body && typeof body === 'object' && body.message) {
          message = body.message
        }
      } catch {
        // ignore body parse errors
      }
      throw new Error(message)
    }

    const blob = await res.blob()
    const contentDisposition = res.headers.get('content-disposition') || ''
    const filenameMatch = contentDisposition.match(/filename=\"?([^\";]+)\"?/)
    const filename = filenameMatch ? filenameMatch[1] : 'report.csv'
    return { blob, filename }
  }

  return {
    get: (path) => request(path, { method: 'GET' }),
    post: (path, data) =>
      request(path, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
        },
        body: JSON.stringify(data),
      }),
    downloadBlob,
  }
}
