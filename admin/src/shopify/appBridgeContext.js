import { createContext, useContext } from 'react'

export const AppBridgeContext = createContext(null)

export function useAppBridge() {
  if (typeof window !== 'undefined' && window.shopify) {
    return window.shopify
  }

  const app = useContext(AppBridgeContext)
  if (!app) {
    throw new Error('App Bridge app is not available')
  }
  return app
}
