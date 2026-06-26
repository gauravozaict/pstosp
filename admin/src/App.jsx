import {
  Frame,
  Navigation,
  Page,
  Layout,
  Card,
  Text,
  TextField,
  Button,
  Select,
  InlineStack,
  BlockStack,
  Banner,
  Spinner,
  Box,
  Divider,
  List,
  Toast,
  ButtonGroup,
  TextContainer,
  Modal,
  Tooltip,
  Badge,
  Checkbox,
  Collapsible,
  Link,
} from '@shopify/polaris'
import { HomeIcon, ViewIcon, ImportIcon } from '@shopify/polaris-icons'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useApiClient } from './api/client'
import { useAppBridge } from './shopify/appBridgeContext'
import { redirectToShopifyAuth } from './shopify/reauth'
import { withEmbeddedParams } from './shopify/embeddedParams'

const MigrationIcon = `
<svg viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg">
  <path d="M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16Zm1 4a1 1 0 1 1 2 0v2.5a1 1 0 0 1-.293.707l-2.5 2.5a1 1 0 1 1-1.414-1.414L11 8.086V6Z" />
  <path d="M6 6a1 1 0 0 1 1-1h2a1 1 0 1 1 0 2H8v6h1a1 1 0 1 1 0 2H7a1 1 0 0 1-1-1V6Z" />
</svg>
`

function getRouteFromLocation() {
  const url = new URL(window.location.href)
  const route = url.searchParams.get('page')
  if (route === 'migration') return 'migration'
  return 'dashboard'
}

function navigate(route) {
  const url = new URL(window.location.href)
  url.searchParams.set('page', route)
  window.history.replaceState({}, '', url.toString())
}

function getRouteUrl(route) {
  const url = new URL(window.location.href)
  url.searchParams.set('page', route)
  return url.toString()
}

function LanguageSelectionCard({ api, languageConfig, onSave, saving }) {
  const [localConfig, setLocalConfig] = useState(null)
  const [fetching, setFetching] = useState(false)
  const [fetchError, setFetchError] = useState(null)
  const [dirty, setDirty] = useState(false)

  const mergeLanguages = useCallback((fetched, saved) => {
    const savedById = {}
    if (Array.isArray(saved)) {
      saved.forEach((l) => { if (l?.id) savedById[l.id] = l })
    }
    return fetched.map((lang) => ({
      ...lang,
      enabled: savedById[lang.id]?.enabled ?? false,
    }))
  }, [])

  useEffect(() => {
    setFetching(true)
    setFetchError(null)
    api.get('/api/prestashop-languages')
      .then((data) => {
        const fetched = Array.isArray(data?.languages) ? data.languages : []
        setLocalConfig(mergeLanguages(fetched, languageConfig))
        setFetching(false)
      })
      .catch((e) => {
        setFetchError(e?.message || 'Failed to fetch languages from Prestashop')
        if (Array.isArray(languageConfig) && languageConfig.length > 0) {
          setLocalConfig(languageConfig.map((l) => ({ ...l, enabled: l.enabled ?? false })))
        }
        setFetching(false)
      })
  }, [api, languageConfig, mergeLanguages])

  const handleToggle = useCallback((id) => {
    setLocalConfig((prev) =>
      prev.map((l) => l.id === id ? { ...l, enabled: !l.enabled } : l)
    )
    setDirty(true)
  }, [])

  const handleSave = useCallback(() => {
    if (!localConfig) return
    onSave(localConfig)
    setDirty(false)
  }, [localConfig, onSave])

  const enabledCount = Array.isArray(localConfig) ? localConfig.filter((l) => l.enabled).length : 0

  return (
    <Box paddingBlockStart="400">
      <BlockStack gap="300">
        <div style={{ display: 'flex', alignItems: 'center', gap: '8px', justifyContent: 'space-between' }}>
          <div>
            <Text as="h3" variant="headingSm">Translation Languages</Text>
            <Text as="p" tone="subdued" variant="bodySm">
              Select which Prestashop languages to migrate as translations to Shopify.
              Leave all unchecked to skip translation migration.
            </Text>
          </div>
          {fetching && <Spinner size="small" />}
        </div>

        {fetchError && (
          <Banner status="warning" title="Could not fetch languages">
            <p>{fetchError}</p>
          </Banner>
        )}

        {!fetching && Array.isArray(localConfig) && localConfig.length === 0 && (
          <Text as="p" tone="subdued" variant="bodySm">
            No active languages found in your Prestashop store.
          </Text>
        )}

        {Array.isArray(localConfig) && localConfig.length > 0 && (
          <div style={{
            display: 'grid',
            gridTemplateColumns: 'repeat(auto-fill, minmax(200px, 1fr))',
            gap: '8px',
            padding: '12px',
            background: 'var(--p-color-bg-surface-secondary)',
            borderRadius: '8px',
            border: '1px solid var(--p-color-border-subdued)',
          }}>
            {localConfig.map((lang) => (
              <label
                key={lang.id}
                htmlFor={`lang-${lang.id}`}
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  gap: '8px',
                  padding: '8px 10px',
                  borderRadius: '6px',
                  cursor: 'pointer',
                  background: lang.enabled ? 'rgba(26,127,90,0.08)' : 'transparent',
                  border: lang.enabled ? '1px solid rgba(26,127,90,0.3)' : '1px solid transparent',
                  transition: 'all 0.15s ease',
                }}
              >
                <input
                  id={`lang-${lang.id}`}
                  type="checkbox"
                  checked={!!lang.enabled}
                  onChange={() => handleToggle(lang.id)}
                  style={{ accentColor: '#1a7f5a', width: '15px', height: '15px', cursor: 'pointer' }}
                />
                <div>
                  <Text as="span" variant="bodySm" fontWeight={lang.enabled ? 'semibold' : 'regular'}>
                    {lang.name || lang.locale}
                  </Text>
                  {lang.locale && lang.locale !== lang.name && (
                    <Text as="p" variant="bodySm" tone="subdued">{lang.locale}</Text>
                  )}
                </div>
              </label>
            ))}
          </div>
        )}

        {Array.isArray(localConfig) && localConfig.length > 0 && (
          <InlineStack gap="300" align="space-between" blockAlign="center">
            <Text as="span" tone="subdued" variant="bodySm">
              {enabledCount === 0
                ? 'No languages selected — translations will not be migrated'
                : `${enabledCount} language${enabledCount !== 1 ? 's' : ''} selected for translation migration`}
            </Text>
            <Button
              variant="primary"
              size="slim"
              loading={saving}
              disabled={!dirty && enabledCount === 0}
              onClick={handleSave}
            >
              Save Language Settings
            </Button>
          </InlineStack>
        )}

        <Banner status="info" title="Shopify Languages Setting Note">
          <p>
            Note: You must create and publish the corresponding language option inside Shopify settings under <strong>Settings → Languages</strong>. This is required for Shopify to accept and display these translations.
          </p>
        </Banner>
      </BlockStack>
    </Box>
  )
}

function App() {
  const api = useApiClient()
  const app = useAppBridge()

  const [activePage, setActivePage] = useState(() => getRouteFromLocation())

  useEffect(() => {
    document.body.setAttribute('data-ictech-route', activePage)
  }, [activePage])

  const handleNavigate = useCallback((route) => {
    setActivePage(route)
    navigate(route)
  }, [])

  const [apiUrl, setApiUrl] = useState('')
  const [apiKey, setApiKey] = useState('')
  const [showApiKey, setShowApiKey] = useState(false)
  const [editingApiKey, setEditingApiKey] = useState(false)
  const [debugMode, setDebugMode] = useState(false)
  const [locationGid, setLocationGid] = useState('')
  const [error, setError] = useState(null)
  const [virtualMigrateWithScript, setVirtualMigrateWithScript] = useState(false)
  const [virtualMigrateManually, setVirtualMigrateManually] = useState(false)
  const [virtualSetupOpen, setVirtualSetupOpen] = useState(false)
  const [selectedPrestashopShopId, setSelectedPrestashopShopId] = useState('')

  const saveShopSelection = useMutation({
    mutationFn: (shopId) => api.post('/api/prestashop-connection', {
      prestashop_shop_id: shopId || null,
      prestashop_shop_name: prestashopShops.find(s => String(s.id) === String(shopId))?.name || null,
    }),
    onSuccess: () => {
      connectionQuery.refetch()
      setToast({ content: 'Shop selection saved' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to save shop selection', error: true })
    },
  })

  const handleToggleMigrateWithScript = useCallback((checked) => {
    setVirtualMigrateWithScript(checked)
    if (checked) {
      setVirtualMigrateManually(false)
    }
  }, [])

  const handleToggleMigrateManually = useCallback((checked) => {
    setVirtualMigrateManually(checked)
    if (checked) {
      setVirtualMigrateWithScript(false)
    }
  }, [])

  const [fieldErrors, setFieldErrors] = useState({})
  const [toast, setToast] = useState(null)
  const [preview, setPreview] = useState(null)
  const [categoryPreview, setCategoryPreview] = useState(null)
  const [manufacturerPreview, setManufacturerPreview] = useState(null)
  const [customerPreview, setCustomerPreview] = useState(null)
  const [customerDateMode, setCustomerDateMode] = useState('after')
  const [customerAfterDate, setCustomerAfterDate] = useState('')
  const [customerBeforeDate, setCustomerBeforeDate] = useState('')
  const [customerFilteredPreview, setCustomerFilteredPreview] = useState(null)
  const [customerFilteredModalOpen, setCustomerFilteredModalOpen] = useState(false)
  const [confirmCustomerFilteredStartOpen, setConfirmCustomerFilteredStartOpen] = useState(false)

  const customerAfterInputRef = useRef(null)
  const customerBeforeInputRef = useRef(null)
  const orderAfterInputRef = useRef(null)
  const orderBeforeInputRef = useRef(null)
  const [orderPreview, setOrderPreview] = useState(null)
  const [orderDateMode, setOrderDateMode] = useState('after')
  const [orderAfterDate, setOrderAfterDate] = useState('')
  const [orderBeforeDate, setOrderBeforeDate] = useState('')
  const [orderFilteredPreview, setOrderFilteredPreview] = useState(null)
  const [orderFilteredModalOpen, setOrderFilteredModalOpen] = useState(false)
  const [confirmOrderFilteredStartOpen, setConfirmOrderFilteredStartOpen] = useState(false)
  const [newsletterPreview, setNewsletterPreview] = useState(null)
  const [redirectProductsEnabled, setRedirectProductsEnabled] = useState(true)
  const [redirectCategoriesEnabled, setRedirectCategoriesEnabled] = useState(true)
  const [urlRedirectPreview, setUrlRedirectPreview] = useState(null)
  const [confirmStartOpen, setConfirmStartOpen] = useState(false)
  const [confirmCustomerStartOpen, setConfirmCustomerStartOpen] = useState(false)
  const [confirmOrderStartOpen, setConfirmOrderStartOpen] = useState(false)
  const [confirmNewsletterStartOpen, setConfirmNewsletterStartOpen] = useState(false)
  const [expandedCustomerPreviewId, setExpandedCustomerPreviewId] = useState(null)
  const [expandedOrderPreviewId, setExpandedOrderPreviewId] = useState(null)
  const [expandedNewsletterPreviewId, setExpandedNewsletterPreviewId] = useState(null)
  const [expandedProductPreviewId, setExpandedProductPreviewId] = useState(null)

  // Product filtered migration state
  const [productDateMode, setProductDateMode] = useState('after')
  const [productAfterDate, setProductAfterDate] = useState('')
  const [productBeforeDate, setProductBeforeDate] = useState('')
  const [productFilteredPreview, setProductFilteredPreview] = useState(null)
  const [productFilteredModalOpen, setProductFilteredModalOpen] = useState(false)
  const [confirmProductFilteredStartOpen, setConfirmProductFilteredStartOpen] = useState(false)
  const productAfterInputRef = useRef(null)
  const productBeforeInputRef = useRef(null)

  // State mapping card
  const [stateMappingTab, setStateMappingTab] = useState(0)
  const [stateMappings, setStateMappings] = useState(null)
  const [stateMappingOptions, setStateMappingOptions] = useState(null)
  const [stateMappingDirty, setStateMappingDirty] = useState(false)

  // Order status mapping
  const [orderStatusMappings, setOrderStatusMappings] = useState(null)
  const [orderStatusOptions, setOrderStatusOptions] = useState(null)
  const [orderStatusMappingDirty, setOrderStatusMappingDirty] = useState(false)

  // Wizard state
  const [wizardStep, setWizardStep] = useState(0)

  const connectionQuery = useQuery({
    queryKey: ['prestashop-connection'],
    queryFn: () => api.get('/api/prestashop-connection'),
  })

  useEffect(() => {
    if (connectionQuery.data?.prestashop_shop_id) {
      setSelectedPrestashopShopId(connectionQuery.data.prestashop_shop_id)
    }
  }, [connectionQuery.data])

  const prestashopShopsQuery = useQuery({
    queryKey: ['prestashop-shops', connectionQuery.data?.connected],
    queryFn: () => api.get('/api/prestashop-shops'),
    enabled: connectionQuery.data?.connected === true,
  })

  const previewFilteredOrderMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/orders/preview-filtered', payload),
    onSuccess: (data) => {
      setError(null)
      setOrderFilteredPreview(data)
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to preview filtered orders', error: true })
    },
  })

  const startFilteredOrderMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/orders/start-filtered', payload),
    onSuccess: () => {
      setError(null)
      orderStatusQuery.refetch()
      setToast({ content: 'Filtered order migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start filtered order migration', error: true })
    },
  })

  const previewFilteredCustomerMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/customers/preview-filtered', payload),
    onSuccess: (data) => {
      setError(null)
      setCustomerFilteredPreview(data)
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to preview filtered customers', error: true })
    },
  })

  const startFilteredCustomerMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/customers/start-filtered', payload),
    onSuccess: () => {
      setError(null)
      customerStatusQuery.refetch()
      setToast({ content: 'Filtered customer migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start filtered customer migration', error: true })
    },
  })

  const previewCustomerMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/customers/preview', payload),
    onSuccess: (data) => {
      setCustomerPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      setToast({
        content: `Customer preview loaded: ${items.length}`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Customer preview failed', error: true })
    },
  })

  const previewOrderMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/orders/preview', payload),
    onSuccess: (data) => {
      setOrderPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      setToast({
        content: `Order preview loaded: ${items.length}`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Order preview failed', error: true })
    },
  })

  const previewNewsletterMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/newsletter/preview', payload),
    onSuccess: (data) => {
      setNewsletterPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      setToast({
        content: `Newsletter preview loaded: ${items.length}`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Newsletter preview failed', error: true })
    },
  })

  const previewCategoryMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/categories/preview', payload),
    onSuccess: (data) => {
      setCategoryPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      setToast({
        content: `Category preview loaded: ${items.length}`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Category preview failed', error: true })
    },
  })

  const previewManufacturerMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/manufacturers/preview', payload),
    onSuccess: (data) => {
      setManufacturerPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      setToast({
        content: `Manufacturer preview loaded: ${items.length}`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Manufacturer preview failed', error: true })
    },
  })

  const [marketPreview, setMarketPreview] = useState(null)
  const [confirmMarketStartOpen, setConfirmMarketStartOpen] = useState(false)

  const marketStatusQuery = useQuery({
    queryKey: ['market-migration-status'],
    queryFn: () => api.get('/api/migration/markets/status'),
    refetchInterval: 3000,
  })

  const previewMarketMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/markets/preview', payload),
    onSuccess: (data) => {
      setMarketPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      setToast({
        content: `Sales channel preview loaded: ${items.length} shops`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Sales channel preview failed', error: true })
    },
  })

  const startMarketMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/markets/start', payload),
    onSuccess: () => {
      setError(null)
      marketStatusQuery.refetch()
      setToast({ content: 'Sales channel migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start sales channel migration', error: true })
    },
  })

  const cancelMarketMigration = useMutation({
    mutationFn: () => api.post('/api/migration/markets/cancel', {}),
    onSuccess: () => {
      marketStatusQuery.refetch()
      setToast({ content: 'Sales channel migration cancelled' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to cancel sales channel migration', error: true })
    },
  })

  const previewMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/products/preview', payload),
    onSuccess: (data) => {
      setPreview(data)
      const items = Array.isArray(data?.items) ? data.items : []
      const withIssues = items.filter((i) => Array.isArray(i?.issues) && i.issues.length > 0).length
      setToast({
        content: `Preview loaded: ${items.length} products${withIssues ? `, ${withIssues} with issues` : ''}`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Preview failed', error: true })
    },
  })

  const previewFilteredProductMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/products/preview-filtered', payload),
    onSuccess: (data) => {
      setError(null)
      setProductFilteredPreview(data)
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to preview filtered products', error: true })
    },
  })

  const startFilteredProductMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/products/start-filtered', payload),
    onSuccess: () => {
      setError(null)
      statusQuery.refetch()
      setToast({ content: 'Filtered product migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start filtered product migration', error: true })
    },
  })

  useEffect(() => {
    const d = connectionQuery.data
    if (!d || d.connected !== true) return

    if (typeof d.api_url === 'string' && d.api_url !== '' && apiUrl === '') {
      setApiUrl(d.api_url)
    }
    if (typeof d.debug_mode === 'boolean') {
      setDebugMode(d.debug_mode)
    }
  }, [connectionQuery.data, apiUrl])

  const meQuery = useQuery({
    queryKey: ['me'],
    queryFn: () => api.get('/api/me'),
  })

  const installedAtLabel = useMemo(() => {
    const raw = meQuery.data?.installed_at
    if (!raw) return '-'
    const d = new Date(raw)
    if (Number.isNaN(d.getTime())) return raw
    return d.toLocaleString()
  }, [meQuery.data?.installed_at])

  const locationsQuery = useQuery({
    queryKey: ['locations'],
    queryFn: () => api.get('/api/shopify/locations'),
  })

  const saveLocationMutation = useMutation({
    mutationFn: (gid) => api.post('/api/shopify/location', { location_gid: gid }),
  })

  useEffect(() => {
    if (!meQuery.data?.location_gid || locationGid) return
    setLocationGid(meQuery.data.location_gid)
  }, [meQuery.data?.location_gid, locationGid])

  useEffect(() => {
    if (!locationGid) return
    if (locationGid === meQuery.data?.location_gid) return
    saveLocationMutation.mutate(locationGid)
  }, [locationGid])

  const queueHealthQuery = useQuery({
    queryKey: ['queue-health'],
    queryFn: () => api.get('/api/queue/health'),
    refetchInterval: 10000,
  })

  const categoryStatusQuery = useQuery({
    queryKey: ['category-migration-status'],
    queryFn: () => api.get('/api/migration/categories/status'),
    refetchInterval: 3000,
  })

  const manufacturerStatusQuery = useQuery({
    queryKey: ['manufacturer-migration-status'],
    queryFn: () => api.get('/api/migration/manufacturers/status'),
    refetchInterval: 3000,
  })

  const statusQuery = useQuery({
    queryKey: ['migration-status'],
    queryFn: () => api.get('/api/migration/products/status'),
    refetchInterval: 3000,
  })

  const customerStatusQuery = useQuery({
    queryKey: ['customer-migration-status'],
    queryFn: () => api.get('/api/migration/customers/status'),
    refetchInterval: 3000,
  })

  const orderStatusQuery = useQuery({
    queryKey: ['order-migration-status'],
    queryFn: () => api.get('/api/migration/orders/status'),
    refetchInterval: 3000,
  })

  const newsletterStatusQuery = useQuery({
    queryKey: ['newsletter-migration-status'],
    queryFn: () => api.get('/api/migration/newsletter/status'),
    refetchInterval: 3000,
  })

  const stateMappingQuery = useQuery({
    queryKey: ['state-mappings'],
    queryFn: () => api.get('/api/state-mappings'),
    onSuccess: (data) => {
      if (data?.mappings && !stateMappingDirty) {
        setStateMappings(JSON.parse(JSON.stringify(data.mappings)))
      }
      if (data?.options) {
        setStateMappingOptions(data.options)
      }
    },
  })

  useEffect(() => {
    const data = stateMappingQuery.data
    if (!data) return
    if (data.mappings && !stateMappingDirty) {
      setStateMappings(JSON.parse(JSON.stringify(data.mappings)))
    }
    if (data.options) {
      setStateMappingOptions(data.options)
    }
  }, [stateMappingQuery.data])

  const saveStateMappings = useMutation({
    mutationFn: (payload) => api.post('/api/state-mappings', payload),
    onSuccess: () => {
      setStateMappingDirty(false)
      stateMappingQuery.refetch()
      setToast({ content: 'State mappings saved' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to save state mappings', error: true })
    },
  })

  const orderStatusMappingQuery = useQuery({
    queryKey: ['order-status-mappings'],
    queryFn: () => api.get('/api/order-statuses'),
    refetchInterval: 30000,
    onError: () => {
      // On network/API error, ensure mappings is empty array so UI shows error state
      setOrderStatusMappings([])
    },
  })

  useEffect(() => {
    const data = orderStatusMappingQuery.data
    if (!data) return
    if (data.mappings && !orderStatusMappingDirty) {
      setOrderStatusMappings(JSON.parse(JSON.stringify(data.mappings)))
    }
    if (data.options) {
      setOrderStatusOptions(data.options)
    }
  }, [orderStatusMappingQuery.data])

  const saveOrderStatusMappings = useMutation({
    mutationFn: (payload) => api.post('/api/order-statuses/mappings', payload),
    onSuccess: () => {
      setOrderStatusMappingDirty(false)
      orderStatusMappingQuery.refetch()
      setToast({ content: 'Order status mappings saved' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to save order status mappings', error: true })
    },
  })

  const saveConnection = useMutation({
    mutationFn: (payload) => api.post('/api/prestashop-connection', payload),
    onSuccess: () => {
      setError(null)
      setFieldErrors({})
      connectionQuery.refetch()
      setToast({ content: 'Prestashop connection saved' })
      setShowApiKey(false)
      setEditingApiKey(false)
      setApiKey('')
    },
    onError: (e) => {
      const errors = e?.details?.errors
      if (errors && typeof errors === 'object') {
        setFieldErrors(errors)
        setError(e.details?.message || 'Connection failed')
        setToast({ content: e.details?.message || 'Connection failed', error: true })
        connectionQuery.refetch()
        return
      }

      setFieldErrors({})
      setError(e.message)
      setToast({ content: e.message || 'Failed to save connection', error: true })
      connectionQuery.refetch()
    },
  })

  const startCategoryMigration = useMutation({
    mutationFn: () => api.post('/api/migration/categories/start', {}),
    onSuccess: () => {
      setError(null)
      categoryStatusQuery.refetch()
      setToast({ content: 'Category migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start category migration', error: true })
    },
  })

  const cancelCategoryMigration = useMutation({
    mutationFn: () => api.post('/api/migration/categories/cancel', {}),
    onSuccess: () => {
      categoryStatusQuery.refetch()
      setToast({ content: 'Category migration cancelled' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to cancel category migration', error: true })
    },
  })

  const startManufacturerMigration = useMutation({
    mutationFn: () => api.post('/api/migration/manufacturers/start', {}),
    onSuccess: () => {
      setError(null)
      manufacturerStatusQuery.refetch()
      setToast({ content: 'Brand/supplier migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start brand/supplier migration', error: true })
    },
  })

  const cancelManufacturerMigration = useMutation({
    mutationFn: () => api.post('/api/migration/manufacturers/cancel', {}),
    onSuccess: () => {
      manufacturerStatusQuery.refetch()
      setToast({ content: 'Brand/supplier migration cancelled' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to cancel brand/supplier migration', error: true })
    },
  })

  const startMigration = useMutation({
    mutationFn: () => api.post('/api/migration/products/start', {
      location_gid: locationGid,
      virtual_products_mode: virtualMigrateWithScript ? 'script' : (virtualMigrateManually ? 'manual' : 'skip'),
      prestashop_shop_id: null,
    }),
    onSuccess: () => {
      setError(null)
      statusQuery.refetch()
      setToast({ content: 'Migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start migration', error: true })
    },
  })

  const cancelMigration = useMutation({
    mutationFn: () => api.post('/api/migration/products/cancel', {}),
    onSuccess: () => {
      statusQuery.refetch()
      setToast({ content: 'Migration cancelled' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to cancel migration', error: true })
    },
  })

  const startCustomerMigration = useMutation({
    mutationFn: () => api.post('/api/migration/customers/start', {}),
    onSuccess: () => {
      setError(null)
      customerStatusQuery.refetch()
      setToast({ content: 'Customer migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start customer migration', error: true })
    },
  })

  const cancelCustomerMigration = useMutation({
    mutationFn: () => api.post('/api/migration/customers/cancel', {}),
    onSuccess: () => {
      customerStatusQuery.refetch()
      setToast({ content: 'Customer migration cancelled' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to cancel customer migration', error: true })
    },
  })

  const startOrderMigration = useMutation({
    mutationFn: () => api.post('/api/migration/orders/start', { location_gid: locationGid }),
    onSuccess: () => {
      setError(null)
      orderStatusQuery.refetch()
      setToast({ content: 'Order migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start order migration', error: true })
    },
  })

  const cancelOrderMigration = useMutation({
    mutationFn: () => api.post('/api/migration/orders/cancel', {}),
    onSuccess: () => {
      orderStatusQuery.refetch()
      setToast({ content: 'Order migration cancelled' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to cancel order migration', error: true })
    },
  })

  const startNewsletterMigration = useMutation({
    mutationFn: () => api.post('/api/migration/newsletter/start', {}),
    onSuccess: () => {
      setError(null)
      newsletterStatusQuery.refetch()
      setToast({ content: 'Newsletter migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start newsletter migration', error: true })
    },
  })

  const cancelNewsletterMigration = useMutation({
    mutationFn: () => api.post('/api/migration/newsletter/cancel', {}),
    onSuccess: () => {
      newsletterStatusQuery.refetch()
      setToast({ content: 'Newsletter migration cancelled' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to cancel newsletter migration', error: true })
    },
  })

  // Discount migration state
  const [discountPreview, setDiscountPreview] = useState(null)
  const [confirmDiscountStartOpen, setConfirmDiscountStartOpen] = useState(false)

  const discountStatusQuery = useQuery({
    queryKey: ['discount-migration-status'],
    queryFn: () => api.get('/api/migration/discounts/status'),
    refetchInterval: 3000,
  })

  const previewDiscountMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/discounts/preview', payload),
    onSuccess: (data) => {
      setDiscountPreview(data)
      setToast({ content: `Discount preview loaded: ${Array.isArray(data?.items) ? data.items.length : 0}` })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'Discount preview failed', error: true })
    },
  })

  const startDiscountMigration = useMutation({
    mutationFn: () => api.post('/api/migration/discounts/start', {}),
    onSuccess: () => {
      discountStatusQuery.refetch()
      setToast({ content: 'Discount migration started' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to start discount migration', error: true })
    },
  })

  const cancelDiscountMigration = useMutation({
    mutationFn: () => api.post('/api/migration/discounts/cancel', {}),
    onSuccess: () => {
      discountStatusQuery.refetch()
      setToast({ content: 'Discount migration cancelled' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to cancel discount migration', error: true })
    },
  })

  const urlRedirectStatusQuery = useQuery({
    queryKey: ['url-redirect-migration-status'],
    queryFn: () => api.get('/api/migration/url-redirects/status'),
    refetchInterval: 3000,
  })

  const startUrlRedirectMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/url-redirects/start', payload),
    onSuccess: () => {
      setError(null)
      urlRedirectStatusQuery.refetch()
      setToast({ content: 'URL redirect migration started' })
    },
    onError: (e) => {
      setError(e.message)
      setToast({ content: e.message || 'Failed to start URL redirect migration', error: true })
    },
  })

  const cancelUrlRedirectMigration = useMutation({
    mutationFn: () => api.post('/api/migration/url-redirects/cancel', {}),
    onSuccess: () => {
      urlRedirectStatusQuery.refetch()
      setToast({ content: 'URL redirect migration cancelled' })
    },
    onError: (e) => {
      setToast({ content: e.message || 'Failed to cancel URL redirect migration', error: true })
    },
  })

  const previewUrlRedirectMigration = useMutation({
    mutationFn: (payload) => api.post('/api/migration/url-redirects/preview', payload),
    onSuccess: (data) => {
      setUrlRedirectPreview(data)
      const count = Array.isArray(data?.items) ? data.items.length : 0
      setToast({
        content: `URL redirect preview loaded: ${count} items`,
      })
    },
    onError: (e) => {
      setToast({ content: e?.message || 'URL redirect preview failed', error: true })
    },
  })

  const locations = locationsQuery.data?.locations || []
  useEffect(() => {
    if (locationGid) return
    if (!Array.isArray(locations)) return
    if (locations.length === 1 && locations[0]?.id) {
      setLocationGid(locations[0].id)
    }
  }, [locations, locationGid])

  const locationOptions = useMemo(() => {
    return [
      { label: 'Select a location', value: '' },
      ...locations
        .filter((l) => l?.id)
        .map((l) => ({
          label: `${l.name}${l.is_active ? '' : ' (inactive)'}`,
          value: l.id,
        })),
    ]
  }, [locations])

  const prestashopShops = Array.isArray(prestashopShopsQuery.data?.shops) ? prestashopShopsQuery.data.shops : []
  const shopOptions = useMemo(() => {
    const opts = [{ label: 'All Shops (Global Migration)', value: '' }]
    prestashopShops.forEach((s) => {
      opts.push({ label: `${s.name} (ID: ${s.id})`, value: String(s.id) })
    })
    return opts
  }, [prestashopShops])

  const workerOnline = queueHealthQuery.data?.worker_online === true
  const connected = connectionQuery.data?.connected === true

  const [tick, setTick] = useState(0)

  const orderRun = orderStatusQuery.data?.run || null
  const isOrderRunning = orderRun?.status === 'running' || orderRun?.status === 'queued'
  const orderPrerequisites = orderStatusQuery.data?.prerequisites || null
  const orderPrerequisitesReady = orderPrerequisites?.ready === true
  const orderPrerequisiteMessages = Array.isArray(orderPrerequisites?.messages) ? orderPrerequisites.messages : []
  const canStartOrders = connected && workerOnline && orderPrerequisitesReady && !isOrderRunning
  const orderFilteredPreviewTotal = typeof orderFilteredPreview?.total === 'number' ? orderFilteredPreview.total : null
  const canStartOrderFiltered = connected && workerOnline && orderPrerequisitesReady && !isOrderRunning

  const newsletterRun = newsletterStatusQuery.data?.run || null
  const isNewsletterRunning = newsletterRun?.status === 'running' || newsletterRun?.status === 'queued'
  const newsletterPrerequisites = newsletterStatusQuery.data?.prerequisites || null
  const newsletterPrerequisitesReady = newsletterPrerequisites?.ready === true
  const newsletterPrerequisiteMessages = Array.isArray(newsletterPrerequisites?.messages) ? newsletterPrerequisites.messages : []
  const canStartNewsletter = connected && workerOnline && newsletterPrerequisitesReady && !isNewsletterRunning

  const urlRedirectRun = urlRedirectStatusQuery.data?.run || null
  const isUrlRedirectRunning = urlRedirectRun?.status === 'running' || urlRedirectRun?.status === 'queued'
  const canStartUrlRedirect = connected && workerOnline && !isUrlRedirectRunning

  const orderDurationLabel = useMemo(() => {
    if (!orderRun) return null

    let seconds = null

    if (typeof orderRun.duration_seconds === 'number') {
      seconds = orderRun.duration_seconds
    } else if (orderRun.started_at) {
      const start = new Date(orderRun.started_at)
      const end = orderRun.finished_at ? new Date(orderRun.finished_at) : new Date()
      const ms = end.getTime() - start.getTime()
      if (Number.isFinite(ms) && ms > 0) {
        seconds = Math.floor(ms / 1000)
      }
    }

    if (seconds == null) return null
    const m = Math.floor(seconds / 60)
    const s = seconds % 60
    return `${m}m ${s}s`
  }, [orderRun?.duration_seconds, orderRun?.started_at, orderRun?.finished_at, tick])

  const newsletterDurationLabel = useMemo(() => {
    if (!newsletterRun) return null

    let seconds = null

    if (typeof newsletterRun.duration_seconds === 'number') {
      seconds = newsletterRun.duration_seconds
    } else if (newsletterRun.started_at) {
      const start = new Date(newsletterRun.started_at)
      const end = newsletterRun.finished_at ? new Date(newsletterRun.finished_at) : new Date()
      const ms = end.getTime() - start.getTime()
      if (Number.isFinite(ms) && ms > 0) {
        seconds = Math.floor(ms / 1000)
      }
    }

    if (seconds == null) return null
    const m = Math.floor(seconds / 60)
    const s = seconds % 60
    return `${m}m ${s}s`
  }, [newsletterRun?.duration_seconds, newsletterRun?.started_at, newsletterRun?.finished_at, tick])

  const urlRedirectDurationLabel = useMemo(() => {
    if (!urlRedirectRun) return null

    let seconds = null

    if (typeof urlRedirectRun.duration_seconds === 'number') {
      seconds = urlRedirectRun.duration_seconds
    } else if (urlRedirectRun.started_at) {
      const start = new Date(urlRedirectRun.started_at)
      const end = urlRedirectRun.finished_at ? new Date(urlRedirectRun.finished_at) : new Date()
      const ms = end.getTime() - start.getTime()
      if (Number.isFinite(ms) && ms > 0) {
        seconds = Math.floor(ms / 1000)
      }
    }

    if (seconds == null) return null
    const m = Math.floor(seconds / 60)
    const s = seconds % 60
    return `${m}m ${s}s`
  }, [urlRedirectRun?.duration_seconds, urlRedirectRun?.started_at, urlRedirectRun?.finished_at, tick])

  const orderPreviewItems = useMemo(() => {
    return Array.isArray(orderPreview?.items) ? orderPreview.items : []
  }, [orderPreview])

  const newsletterPreviewItems = useMemo(() => {
    return Array.isArray(newsletterPreview?.items) ? newsletterPreview.items : []
  }, [newsletterPreview])

  const isOrderFinishedSuccess = orderRun?.status === 'finished' && (orderRun?.succeeded || 0) > 0
  const orderSkippedCount = orderRun
    ? Math.max(0, Number(orderRun.processed || 0) - Number(orderRun.succeeded || 0) - Number(orderRun.failed || 0))
    : 0
  const isOrderFinishedNoChanges =
    orderRun?.status === 'finished' && (orderRun?.succeeded || 0) === 0 && (orderRun?.failed || 0) === 0 && orderSkippedCount > 0

  const recentOrderFailedItems = useMemo(() => {
    const items = orderStatusQuery.data?.recent_failed_items
    return Array.isArray(items) ? items : []
  }, [orderStatusQuery.data])

  const recentNewsletterFailedItems = useMemo(() => {
    const items = newsletterStatusQuery.data?.recent_failed_items
    return Array.isArray(items) ? items : []
  }, [newsletterStatusQuery.data])

  const urlRedirectMappingCounts = urlRedirectStatusQuery.data?.mapping_counts || null
  const urlRedirectPreviewItems = useMemo(() => {
    return Array.isArray(urlRedirectPreview?.items) ? urlRedirectPreview.items : []
  }, [urlRedirectPreview])
  const recentUrlRedirectFailedItems = useMemo(() => {
    const items = urlRedirectStatusQuery.data?.recent_failed_items
    return Array.isArray(items) ? items : []
  }, [urlRedirectStatusQuery.data])
  const apiKeySaved = connectionQuery.data?.api_key_saved === true
  const categoryRun = categoryStatusQuery.data?.run
  const isCategoryRunning = categoryRun?.status === 'running' || categoryRun?.status === 'queued'
  const manufacturerRun = manufacturerStatusQuery.data?.run
  const isManufacturerRunning = manufacturerRun?.status === 'running' || manufacturerRun?.status === 'queued'
  const manufacturerPreviewItems = useMemo(() => {
    return Array.isArray(manufacturerPreview?.items) ? manufacturerPreview.items : []
  }, [manufacturerPreview])

  const run = statusQuery.data?.run
  const recentFailedItems = Array.isArray(statusQuery.data?.recent_failed_items) ? statusQuery.data.recent_failed_items : []

  const customerRun = customerStatusQuery.data?.run
  const recentCustomerFailedItems = Array.isArray(customerStatusQuery.data?.recent_failed_items)
    ? customerStatusQuery.data.recent_failed_items
    : []


  const isFinishedSuccess =
    run &&
    run.status === 'finished' &&
    Number(run.failed || 0) === 0 &&
    Number(run.succeeded || 0) > 0

  const skippedCount = run ? Math.max(0, Number(run.processed || 0) - Number(run.succeeded || 0) - Number(run.failed || 0)) : 0

  const isFinishedNoChanges =
    run &&
    run.status === 'finished' &&
    Number(run.failed || 0) === 0 &&
    Number(run.succeeded || 0) === 0 &&
    skippedCount > 0

  const canStart = connected && workerOnline && locationGid && (!run || !['queued', 'running'].includes(run.status))
  const isRunning = run && ['queued', 'running'].includes(run.status)
  const previewItems = Array.isArray(preview?.items) ? preview.items : []
  const isReMigration = preview?.is_re_migration === true
  const productFilteredPreviewTotal = typeof productFilteredPreview?.total === 'number' ? productFilteredPreview.total : null
  const canStartProductFiltered = connected && workerOnline && locationGid && !isRunning

  const canStartCustomers = connected && workerOnline && (!customerRun || !['queued', 'running'].includes(customerRun.status))
  const isCustomerRunning = customerRun && ['queued', 'running'].includes(customerRun.status)
  const customerPreviewItems = Array.isArray(customerPreview?.items) ? customerPreview.items : []
  const customerFilteredPreviewTotal = typeof customerFilteredPreview?.total === 'number' ? customerFilteredPreview.total : null
  const canStartCustomerFiltered = connected && workerOnline && !isCustomerRunning

  const discountRun = discountStatusQuery.data?.run || null
  const isDiscountRunning = discountRun?.status === 'running' || discountRun?.status === 'queued'
  const canStartDiscounts = connected && workerOnline && !isDiscountRunning
  const discountPreviewItems = useMemo(() => Array.isArray(discountPreview?.items) ? discountPreview.items : [], [discountPreview])
  const discountDurationLabel = useMemo(() => {
    if (!discountRun) return null
    const seconds = typeof discountRun.duration_seconds === 'number'
      ? discountRun.duration_seconds
      : discountRun.started_at ? Math.max(0, Math.floor((Date.now() - new Date(discountRun.started_at).getTime()) / 1000)) : null
    if (seconds == null) return null
    const m = Math.floor(seconds / 60); const s = seconds % 60
    return `${m}m ${s}s`
  }, [discountRun?.duration_seconds, discountRun?.started_at, discountRun?.finished_at, tick])
  const discountSkippedCount = discountRun ? Math.max(0, Number(discountRun.processed || 0) - Number(discountRun.succeeded || 0) - Number(discountRun.failed || 0)) : 0
  const recentDiscountFailedItems = useMemo(() => Array.isArray(discountStatusQuery.data?.recent_failed_items) ? discountStatusQuery.data.recent_failed_items : [], [discountStatusQuery.data])

  const marketRun = marketStatusQuery.data?.run || null
  const isMarketRunning = marketRun?.status === 'running' || marketRun?.status === 'queued'
  const marketSkippedCount = marketRun
    ? Math.max(0, Number(marketRun.processed || 0) - Number(marketRun.succeeded || 0) - Number(marketRun.failed || 0))
    : 0
  const marketDurationLabel = useMemo(() => {
    if (!marketRun) return null
    const seconds = typeof marketRun.duration_seconds === 'number'
      ? marketRun.duration_seconds
      : marketRun.started_at ? Math.max(0, Math.floor((Date.now() - new Date(marketRun.started_at).getTime()) / 1000)) : null
    if (seconds == null) return null
    const m = Math.floor(seconds / 60); const s = seconds % 60
    return `${m}m ${s}s`
  }, [marketRun?.duration_seconds, marketRun?.started_at, tick])
  const recentMarketFailedItems = useMemo(() => Array.isArray(marketStatusQuery.data?.recent_failed_items) ? marketStatusQuery.data.recent_failed_items : [], [marketStatusQuery.data])

  useEffect(() => {
    if (!isRunning && !isCustomerRunning && !isOrderRunning && !isNewsletterRunning && !isManufacturerRunning && !isCategoryRunning && !isUrlRedirectRunning && !isDiscountRunning && !isMarketRunning) return
    const id = setInterval(() => setTick((t) => t + 1), 1000)
    return () => clearInterval(id)
  }, [isRunning, isCustomerRunning, isOrderRunning, isNewsletterRunning, isManufacturerRunning, isCategoryRunning, isUrlRedirectRunning, isDiscountRunning, isMarketRunning])

  const formatDurationSeconds = useCallback((seconds) => {
    if (seconds == null) return null
    const h = Math.floor(seconds / 3600)
    const m = Math.floor((seconds % 3600) / 60)
    const s = seconds % 60
    if (h > 0) return `${h}h ${m}m ${s}s`
    if (m > 0) return `${m}m ${s}s`
    return `${s}s`
  }, [])

  const durationSecondsFromRun = useCallback((migrationRun) => {
    if (!migrationRun) return null
    if (typeof migrationRun.duration_seconds === 'number') {
      return migrationRun.duration_seconds
    }
    if (migrationRun.started_at) {
      const d = new Date(migrationRun.started_at)
      if (!Number.isNaN(d.getTime())) {
        return Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000))
      }
    }
    return null
  }, [])

  const handleDownloadReport = useCallback(async (migrationRun) => {
    if (!migrationRun?.report_download_url) return
    try {
      const { blob, filename } = await api.downloadBlob(migrationRun.report_download_url, { method: 'GET' })
      const url = window.URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = filename || `migration-run-${migrationRun.id}.csv`
      document.body.appendChild(a)
      a.click()
      a.remove()
      window.URL.revokeObjectURL(url)
    } catch (e) {
      setToast({ content: e?.message || 'Failed to download report', error: true })
    }
  }, [api])

  const handleDownloadBridgeScript = useCallback(() => {
    const code = `
<?php
/**
 * ICTECH PrestaShop Bridge
 *
 * Place this file in the root directory of your PrestaShop installation
 * (e.g. https://yourstore.com/ict-bridge.php).
 *
 * Provides secure server-to-server endpoints required by the
 * ICTECH P2S Migrator Shopify app:
 *
 *   action=list_downloads  — Returns virtual product download metadata
 *                            for all PrestaShop versions including 8.x and 9.x.
 *   action=download        — Serves a virtual product file binary.
 *   action=pdf             — Generates order PDF (invoice, delivery slip).
 *
 * Security: all actions require a valid PrestaShop webservice key.
 */

// ---------------------------------------------------------------------------
// 1. Helper function for query parameters
// ---------------------------------------------------------------------------
function getParam(string $key, string $default = ''): string
{
    return $_POST[$key] ?? $_GET[$key] ?? $default;
}

// ---------------------------------------------------------------------------
// 2. Load Database Credentials (Decoupled from PrestaShop legacy bootstrapping)
// ---------------------------------------------------------------------------
$dbHost = 'localhost';
$dbPort = '3306';
$dbName = '';
$dbUser = '';
$dbPassword = '';
$dbPrefix = 'ps_';
$credentialsFound = false;

// Strategy A: PrestaShop 1.7, 8.x, 9.x parameters file
$parametersFile = dirname(__FILE__) . '/app/config/parameters.php';
if (file_exists($parametersFile)) {
    try {
        $params = require $parametersFile;
        if (is_array($params) && isset($params['parameters'])) {
            $dbHost = $params['parameters']['database_host'] ?? $dbHost;
            $dbPort = $params['parameters']['database_port'] ?? $dbPort;
            $dbName = $params['parameters']['database_name'] ?? $dbName;
            $dbUser = $params['parameters']['database_user'] ?? $dbUser;
            $dbPassword = $params['parameters']['database_password'] ?? $dbPassword;
            $dbPrefix = $params['parameters']['database_prefix'] ?? $dbPrefix;
            $credentialsFound = true;
        }
    } catch (Throwable $e) {
        // Fallback if parsing fails
    }
}

// Strategy B: Legacy config file (PrestaShop 1.6 / older fallback)
if (!$credentialsFound) {
    $settingsFile = dirname(__FILE__) . '/config/settings.inc.php';
    if (file_exists($settingsFile)) {
        try {
            include_once $settingsFile;
            if (defined('_DB_SERVER_')) {
                $dbHost = _DB_SERVER_;
                $dbName = _DB_NAME_;
                $dbUser = _DB_USER_;
                $dbPassword = _DB_PASSWD_;
                $dbPrefix = _DB_PREFIX_;
                $credentialsFound = true;
            }
        } catch (Throwable $e) {
            // Fallback
        }
    }
}

if ($dbName === '' || $dbUser === '') {
    header('HTTP/1.0 500 Internal Server Error');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unable to read PrestaShop database credentials.']);
    exit;
}

// ---------------------------------------------------------------------------
// 3. Establish PDO Connection
// ---------------------------------------------------------------------------
try {
    $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    header('HTTP/1.0 500 Internal Server Error');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

// ---------------------------------------------------------------------------
// 4. Authenticate via PrestaShop webservice key
// ---------------------------------------------------------------------------
$wsKey = getParam('ws_key', '');
if ($wsKey === '') {
    header('HTTP/1.0 401 Unauthorized');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Missing ws_key parameter.']);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT \`key\` FROM \`' . $dbPrefix . 'webservice_account\` WHERE \`key\` = :ws_key AND \`active\` = 1');
    $stmt->execute(['ws_key' => $wsKey]);
    $account = $stmt->fetch();
} catch (PDOException $e) {
    header('HTTP/1.0 500 Internal Server Error');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Webservice authentication query failed: ' . $e->getMessage()]);
    exit;
}

if (!$account) {
    header('HTTP/1.0 401 Unauthorized');
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid webservice key.']);
    exit;
}

// ---------------------------------------------------------------------------
// 5. Route Action
// ---------------------------------------------------------------------------
$action = getParam('action', '');

switch ($action) {
    case 'list_downloads':
        handleListDownloads($pdo, $dbPrefix);
        break;

    case 'download':
        handleDownload($pdo, $dbPrefix);
        break;

    case 'pdf':
        handlePdf();
        break;

    default:
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unknown action. Supported: list_downloads, download, pdf.']);
        break;
}

// ---------------------------------------------------------------------------
// 6. Handlers
// ---------------------------------------------------------------------------

/**
 * list_downloads — Returns virtual product download records for a product.
 */
function handleListDownloads(PDO $pdo, string $dbPrefix): void
{
    $productId = (int) getParam('id_product', '0');
    if ($productId <= 0) {
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing or invalid id_product.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT id_product_download, id_product, display_filename, filename,
                   nb_days_accessible, nb_downloadable, date_expiration, active
            FROM \`' . $dbPrefix . 'product_download\`
            WHERE id_product = :product_id AND active = 1
        ');
        $stmt->execute(['product_id' => $productId]);
        $rows = $stmt->fetchAll();
        
        header('Content-Type: application/json');
        echo json_encode($rows ?: []);
    } catch (PDOException $e) {
        header('HTTP/1.0 500 Internal Server Error');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Database query failed: ' . $e->getMessage()]);
    }
}

/**
 * download — Serves a virtual product file binary.
 */
function handleDownload(PDO $pdo, string $dbPrefix): void
{
    $hash = getParam('hash', '');
    if ($hash === '') {
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing hash parameter.']);
        exit;
    }

    $hash = ltrim($hash, '/\\\\');
    $filePath = dirname(__FILE__) . '/download/' . $hash;

    if (!file_exists($filePath)) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'File not found.']);
        exit;
    }

    $fileName = $hash;
    try {
        $stmt = $pdo->prepare('
            SELECT display_filename 
            FROM \`' . $dbPrefix . 'product_download\`
            WHERE filename = :filename LIMIT 1
        ');
        $stmt->execute(['filename' => $hash]);
        $row = $stmt->fetch();
        if ($row && !empty($row['display_filename'])) {
            $fileName = $row['display_filename'];
        }
    } catch (PDOException $e) {
        // Fallback to hash name if DB lookup fails
    }

    $mime = 'application/octet-stream';
    if (function_exists('mime_content_type')) {
        $mime = mime_content_type($filePath) ?: 'application/octet-stream';
    }
    $size = filesize($filePath);

    while (ob_get_level()) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Content-Disposition: attachment; filename="' . addslashes($fileName) . '"');
    header('Cache-Control: private, no-cache');
    header('Pragma: no-cache');
    readfile($filePath);
    exit;
}

/**
 * pdf — Generates and returns an order PDF (requires full PrestaShop bootstrapping).
 */
function handlePdf(): void
{
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);

    $type = getParam('type', '');
    $idOrder = (int) getParam('id_order', '0');

    if ($idOrder <= 0 || !in_array($type, ['invoice', 'delivery'], true)) {
        header('HTTP/1.0 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Missing or invalid type/id_order parameters.']);
        exit;
    }

    // Bootstrap PrestaShop legacy config only for PDF rendering
    $configPath = dirname(__FILE__) . '/config/config.inc.php';
    if (!file_exists($configPath)) {
        header('HTTP/1.0 500 Internal Server Error');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'PrestaShop configuration file not found. Place this bridge in your PrestaShop root.']);
        exit;
    }

    require_once $configPath;

    $order = new Order($idOrder);
    if (!Validate::isLoadedObject($order)) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Order not found']);
        exit;
    }

    $orderInvoiceList = $order->getInvoicesCollection();
    if (!count($orderInvoiceList)) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'No invoices found for this order']);
        exit;
    }

    while (ob_get_level()) {
        ob_end_clean();
    }

    // Boot Symfony Kernel for PS 1.7 / 8 / 9 so PDF generation doesn't crash
    $kernelPath = dirname(__FILE__) . '/app/AppKernel.php';
    if (file_exists($kernelPath)) {
        require_once $kernelPath;
        $frontKernelPath = dirname(__FILE__) . '/app/FrontKernel.php';
        if (file_exists($frontKernelPath)) {
            require_once $frontKernelPath;
            if (class_exists('FrontKernel')) {
                global $kernel;
                $kernel = new FrontKernel('prod', false);
                $kernel->boot();
            }
        } elseif (class_exists('AppKernel') && !(new ReflectionClass('AppKernel'))->isAbstract()) {
            global $kernel;
            $kernel = new AppKernel('prod', false);
            $kernel->boot();
        }
    }

    try {
        $context = Context::getContext();
        $context->shop = new Shop($order->id_shop);
        $context->language = new Language($order->id_lang);
        $context->currency = new Currency($order->id_currency);
        $context->customer = new Customer($order->id_customer);

        if ($type === 'invoice') {
            $pdf = new PDF($orderInvoiceList, 'Invoice', $context->smarty);
        } else {
            $pdf = new PDF($orderInvoiceList, 'DeliverySlip', $context->smarty);
        }

        $pdf->render(true);
        exit;
    } catch (\\Throwable $e) {
        header('HTTP/1.0 500 Internal Server Error');
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Exception during PDF generation: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine()]);
        exit;
    }
}
`
    const blob = new Blob([code], { type: 'application/x-httpd-php' })
    const url = window.URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = 'ict-bridge.php'
    document.body.appendChild(a)
    a.click()
    a.remove()
    window.URL.revokeObjectURL(url)
  }, [])

  const durationLabel = useMemo(() => {
    return formatDurationSeconds(durationSecondsFromRun(run))
  }, [run, formatDurationSeconds, durationSecondsFromRun, tick])

  const categoryDurationLabel = useMemo(() => {
    return formatDurationSeconds(durationSecondsFromRun(categoryRun))
  }, [categoryRun, formatDurationSeconds, durationSecondsFromRun, tick])

  const categorySkippedCount = categoryRun
    ? Math.max(0, Number(categoryRun.processed || 0) - Number(categoryRun.succeeded || 0) - Number(categoryRun.failed || 0))
    : 0

  const categoryRecentFailedItems = Array.isArray(categoryStatusQuery.data?.recent_failed_items)
    ? categoryStatusQuery.data.recent_failed_items
    : []

  const categoryPreviewItems = useMemo(() => {
    return Array.isArray(categoryPreview?.items) ? categoryPreview.items : []
  }, [categoryPreview])

  const manufacturerDurationLabel = useMemo(() => {
    return formatDurationSeconds(durationSecondsFromRun(manufacturerRun))
  }, [manufacturerRun, formatDurationSeconds, durationSecondsFromRun, tick])

  const manufacturerSkippedCount = manufacturerRun
    ? Math.max(0, Number(manufacturerRun.processed || 0) - Number(manufacturerRun.succeeded || 0) - Number(manufacturerRun.failed || 0))
    : 0

  const manufacturerRecentFailedItems = Array.isArray(manufacturerStatusQuery.data?.recent_failed_items)
    ? manufacturerStatusQuery.data.recent_failed_items
    : []

  const customerDurationLabel = useMemo(() => {
    if (!customerRun) return null

    let seconds = null

    if (typeof customerRun.duration_seconds === 'number') {
      seconds = customerRun.duration_seconds
    } else if (customerRun.started_at) {
      const d = new Date(customerRun.started_at)
      if (!Number.isNaN(d.getTime())) {
        seconds = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000))
      }
    }

    if (seconds == null) return null

    const h = Math.floor(seconds / 3600)
    const m = Math.floor((seconds % 3600) / 60)
    const s = seconds % 60

    if (h > 0) return `${h}h ${m}m ${s}s`
    if (m > 0) return `${m}m ${s}s`
    return `${s}s`
  }, [customerRun?.duration_seconds, customerRun?.started_at, customerRun?.finished_at, tick])

  const customerSkippedCount = customerRun
    ? Math.max(0, Number(customerRun.processed || 0) - Number(customerRun.succeeded || 0) - Number(customerRun.failed || 0))
    : 0

  const isCustomerFinishedSuccess =
    customerRun &&
    customerRun.status === 'finished' &&
    Number(customerRun.failed || 0) === 0 &&
    Number(customerRun.succeeded || 0) > 0

  const isCustomerFinishedNoChanges =
    customerRun &&
    customerRun.status === 'finished' &&
    Number(customerRun.failed || 0) === 0 &&
    Number(customerRun.succeeded || 0) === 0 &&
    customerSkippedCount > 0

  const navigation = (
    <Navigation location={activePage}>
      <Navigation.Section
        items={[
          {
            label: 'Dashboard',
            icon: HomeIcon,
            selected: activePage === 'dashboard',
            url: getRouteUrl('dashboard'),
            onClick: () => handleNavigate('dashboard'),
          },
          {
            label: 'Migration',
            icon: MigrationIcon,
            selected: activePage === 'migration',
            url: getRouteUrl('migration'),
            onClick: () => handleNavigate('migration'),
          },
        ]}
      />
    </Navigation>
  )

  const dashboardContent = (
    <Page>
      <Layout>
        <Layout.Section>
          {meQuery.isError ? (
            <Banner status="critical" title="Shopify connection error">
              <p>{meQuery.error?.message || 'Failed to load Shopify connection details.'}</p>
            </Banner>
          ) : null}
          {meQuery.data?.needs_reauth ? (
            <Banner tone="warning" title="Shopify permissions update required">
              <BlockStack gap="200">
                <p>
                  This app needs additional permissions
                  {Array.isArray(meQuery.data.missing_scopes) && meQuery.data.missing_scopes.length > 0
                    ? ` (${meQuery.data.missing_scopes.join(', ')})`
                    : ''}
                  . Click below to approve them in Shopify.
                </p>
                {meQuery.data.reauth_url ? (
                  <Button url={withEmbeddedParams(meQuery.data.reauth_url)} target="_top">
                    Approve permissions
                  </Button>
                ) : null}
              </BlockStack>
            </Banner>
          ) : null}
        </Layout.Section>
        <Layout.Section>
          <Card>
            <BlockStack gap="300">
              <Text as="h2" variant="headingMd">
                Welcome
              </Text>
              <Text as="p" tone="subdued">
                Use the navigation to configure PrestaShop access and run your product + variant migration.
              </Text>
              <Divider />
              <InlineStack gap="300" align="start" blockAlign="center">
                <Text as="span">PrestaShop connection:</Text>
                <Text as="span" tone={connected ? 'success' : 'critical'}>
                  {connected ? 'Connected' : 'Not connected'}
                </Text>
                {connectionQuery.isFetching ? <Spinner size="small" /> : null}
              </InlineStack>

              {preview ? (
                <Box paddingBlockStart="200">
                  <Card background="bg-surface-secondary">
                    <BlockStack gap="300">
                      <Text as="h3" variant="headingSm">Preview results</Text>
                      <Text as="p" tone="subdued">Total products in PrestaShop: <Text as="span" fontWeight="semibold">{preview.total ?? '-'}</Text>{preview.page != null ? <> · Page <Text as="span" fontWeight="semibold">{preview.page}</Text></> : null}</Text>
                      {isReMigration ? (
                        <Text as="p" tone="critical">Re-migration mode — only changed products shown. Unchanged products will be skipped.</Text>
                      ) : null}

                      {previewItems.length > 0 ? (
                        <>
                          <div style={{ display: 'grid', gridTemplateColumns: 'auto 1.6fr 100px 100px 90px 110px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                            <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Status</Text>
                            <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Title</Text>
                            <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Vendor</Text>
                            <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Variants</Text>
                            <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Media</Text>
                            <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Details</Text>
                          </div>
                          {previewItems.map((it, idx) => {
                            const issues = Array.isArray(it?.issues) ? it.issues : []
                            const sample = Array.isArray(it?.child_sample) ? it.child_sample : []
                            const cats = Array.isArray(it?.categories) ? it.categories : []
                            const vSample = it?.variant_sample && typeof it.variant_sample === 'object' ? it.variant_sample : null
                            const changes = Array.isArray(it?.changes) ? it.changes : []
                            const changeStatus = it?.change_status || 'new'
                            const expanded = expandedProductPreviewId === it.source_id
                            const hasDetails = sample.length > 0 || vSample || cats.length > 0 || issues.length > 0 || (changeStatus === 'updated' && changes.length > 0)
                            return (
                              <div key={it.source_id} style={{
                                borderBottom: idx < previewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                              }}>
                                <div style={{
                                  display: 'grid',
                                  gridTemplateColumns: 'auto 1.6fr 100px 100px 90px 110px',
                                  gap: '8px',
                                  alignItems: 'center',
                                  padding: '8px 10px',
                                }}>
                                  <InlineStack gap="100">
                                    {changeStatus === 'new'
                                      ? <Badge tone="info">New</Badge>
                                      : changeStatus === 'updated'
                                        ? <Badge tone="warning">Updated</Badge>
                                        : <Badge>Unchanged</Badge>}
                                    {it.ps_product_type === 'pack' ? <Badge tone="attention">Pack</Badge> : null}
                                    {it.ps_product_type === 'virtual' ? <Badge tone="new">Virtual</Badge> : null}
                                  </InlineStack>
                                  <BlockStack gap="0">
                                    <Text as="span" fontWeight="semibold" variant="bodyMd">{it.title || '—'}</Text>
                                    <Text as="span" tone="subdued" variant="bodySm">#{it.source_id} · {it.product_type || 'simple'}</Text>
                                  </BlockStack>
                                  <Text as="span" variant="bodySm">{it.vendor || '—'}</Text>
                                  <Text as="span" variant="bodySm">
                                    {it.variant_count ?? 0}
                                    {it.expected_variant_count != null ? <Text as="span" tone="subdued" variant="bodySm"> / {it.expected_variant_count}</Text> : null}
                                  </Text>
                                  <Text as="span" variant="bodySm">{it.media_count ?? 0}{it.has_cover ? ' ★' : ''}</Text>
                                  {hasDetails ? (
                                    <Button
                                      size="micro"
                                      onClick={() => setExpandedProductPreviewId((prev) => (prev === it.source_id ? null : it.source_id))}
                                    >
                                      {expanded ? 'Hide' : 'Show'}
                                    </Button>
                                  ) : (
                                    <Text as="span" tone="subdued" variant="bodySm">—</Text>
                                  )}
                                </div>
                                {expanded && hasDetails ? (
                                  <Box padding="300" paddingBlockStart="100">
                                    <BlockStack gap="150">
                                      <Text as="p" tone="subdued" variant="bodySm">
                                        PrestaShop children: {it.prestashop_child_count ?? '-'} · Options: {it.option_count ?? '-'} · Bytes: {it.payload_bytes ?? '-'} · SEO: {it.seo_present ? 'Yes' : 'No'} · Categories: {cats.length}
                                      </Text>
                                      {vSample ? (
                                        <Text as="p" tone="subdued" variant="bodySm">
                                          Variant sample — SKU: {vSample.sku || '-'}; Price: {vSample.price || '-'}; Qty: {vSample.qty ?? '-'}; Weight: {vSample.weight ?? '-'}
                                        </Text>
                                      ) : null}
                                      {sample.length > 0 ? (
                                        <Text as="p" tone="subdued" variant="bodySm">
                                          Sample variants: {sample.map((s) => s?.sku || s?.id).filter(Boolean).join(', ')}
                                        </Text>
                                      ) : null}
                                      {changeStatus === 'updated' && changes.length > 0 ? (
                                        <Text as="p" tone="warning" variant="bodySm">
                                          Changes detected: {changes.join(' · ')}
                                        </Text>
                                      ) : null}
                                      {issues.length > 0 ? (
                                        <Text as="p" tone="critical" variant="bodySm">
                                          Issues: {issues.join(' | ')}
                                        </Text>
                                      ) : null}
                                    </BlockStack>
                                  </Box>
                                ) : null}
                              </div>
                            )
                          })}
                        </>
                      ) : (
                        <Text as="p" tone="subdued">No products found in PrestaShop.</Text>
                      )}
                    </BlockStack>
                  </Card>
                </Box>
              ) : null}
            </BlockStack>
          </Card>
        </Layout.Section>

        <Layout.Section>
          <Card>
            <BlockStack gap="300">
              <Text as="h2" variant="headingMd">
                Shopify connection
              </Text>
              <Text as="p" tone="subdued">
                Shopify is connected automatically when you install this app. You do not need to enter Shopify store URL or access tokens.
              </Text>
              <Divider />
              <InlineStack gap="300" align="start" blockAlign="center">
                <Text as="span">Shop:</Text>
                <Text as="span">{meQuery.data?.shop_domain || '-'}</Text>
                <Text as="span" tone="subdued">
                  Installed at: {installedAtLabel}
                </Text>
                {meQuery.isFetching ? <Spinner size="small" /> : null}
              </InlineStack>
            </BlockStack>
          </Card>
        </Layout.Section>

        <Layout.Section>
          <Card>
            <BlockStack gap="400">
              <Text as="h2" variant="headingMd">
                PrestaShop credentials (how to get them)
              </Text>
              <Text as="p" tone="subdued">
                You will need your PrestaShop Admin URL plus a Webservice API key.
              </Text>

              <Card background="bg-surface-secondary">
                <BlockStack gap="200">
                  <Text as="h3" variant="headingSm">
                    Steps
                  </Text>
                  <List type="number">
                    <List.Item>Open your PrestaShop Admin panel.</List.Item>
                    <List.Item>Go to Advanced Parameters → Webservice.</List.Item>
                    <List.Item>Enable the webservice API and create a new API key.</List.Item>
                    <List.Item>Copy the API key (the generated key string).</List.Item>
                    <List.Item>
                      Set the API URL (example): https://your-prestashop-domain.com
                    </List.Item>
                  </List>
                </BlockStack>
              </Card>

              <Banner status="info" title="Tip">
                <p>
                  We will add a guided wizard later. For now, paste the API URL and Webservice key in the Migration page.
                </p>
              </Banner>
            </BlockStack>
          </Card>
        </Layout.Section>
      </Layout>
    </Page>
  )

  // Wizard step completion checks
  const isStep0Complete = connected
  const isStep1Complete = locationGid !== ''
  const isStep2Complete = stateMappings !== null && !stateMappingDirty

  const wizardSteps = [
    { id: 0, label: 'Connection', complete: isStep0Complete },
    { id: 1, label: 'Location', complete: isStep1Complete },
    { id: 2, label: 'Assignments', complete: isStep2Complete },
    { id: 3, label: 'Migration', complete: false },
  ]

  const migrationContent = (
    <Page>
      <Layout>
        {(error || (!queueHealthQuery.isLoading && !workerOnline)) ? (
          <Layout.Section>
            {error ? (
              <Banner status="critical" title="Error">
                <p>{error}</p>
              </Banner>
            ) : null}
            {!queueHealthQuery.isLoading && !workerOnline ? (
              <Banner status="critical" title="Queue worker is offline">
                <p>
                  Migration runs in the background. The server queue worker process must be running for the migration to start.
                </p>
              </Banner>
            ) : null}
          </Layout.Section>
        ) : null}

        {/* Wizard Progress Indicator */}
        <Layout.Section>
          <Card>
            <BlockStack gap="500">
              <div style={{ textAlign: 'center' }}>
                <Text as="h2" variant="headingLg">
                  Migration Setup Wizard
                </Text>
                <Box paddingBlockStart="200">
                  <Text as="p" tone="subdued">
                    Follow these steps to configure and run your migration
                  </Text>
                </Box>
              </div>
              <div style={{
                display: 'flex',
                gap: '0',
                alignItems: 'stretch',
                flexWrap: 'wrap',
                background: 'var(--p-color-bg-surface-secondary)',
                borderRadius: '12px',
                padding: '6px',
                border: '1px solid var(--p-color-border-subdued)'
              }}>
                {wizardSteps.map((step, idx) => (
                  <div key={step.id} style={{ display: 'flex', alignItems: 'center', flex: '1 1 0' }}>
                    <button
                      className="wizard-step-button"
                      onClick={() => setWizardStep(step.id)}
                      style={{
                        flex: 1,
                        padding: '12px 16px',
                        border: 'none',
                        borderBottom: wizardStep === step.id ? '2px solid #29b6f6' : '2px solid transparent',
                        background: 'transparent',
                        color: 'var(--p-color-text)',
                        cursor: 'pointer',
                        fontWeight: wizardStep === step.id ? '600' : '400',
                        fontSize: '14px',
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        gap: '8px',
                        transition: 'border-color 0.2s ease',
                      }}
                      onMouseEnter={(e) => {
                        if (wizardStep !== step.id) {
                          e.currentTarget.style.background = 'var(--p-color-bg-surface-hover)'
                        }
                      }}
                      onMouseLeave={(e) => {
                        if (wizardStep !== step.id) {
                          e.currentTarget.style.background = 'transparent'
                        }
                      }}
                    >
                      <span style={{
                        display: 'inline-flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        width: '28px',
                        height: '28px',
                        borderRadius: '50%',
                        background: 'var(--p-color-bg-surface-tertiary)',
                        color: 'var(--p-color-text-subdued)',
                        fontSize: '13px',
                        fontWeight: '700',
                        flexShrink: 0,
                      }}>
                        {idx + 1}
                      </span>
                      <span style={{
                        fontWeight: wizardStep === step.id ? '600' : '400',
                      }}>{step.label}</span>
                    </button>
                    {idx < wizardSteps.length - 1 && (
                      <div style={{
                        width: '20px',
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        color: 'var(--p-color-text-subdued)',
                        fontSize: '14px',
                        flexShrink: 0,
                      }}>
                        →
                      </div>
                    )}
                  </div>
                ))}
              </div>
            </BlockStack>
          </Card>
        </Layout.Section>

        {/* Step 0: Connection */}
        {wizardStep === 0 && (
          <Layout.Section>
            <Card>
              <BlockStack gap="400">
                <Text as="h2" variant="headingMd">
                  Step 1: Connect Prestashop
                </Text>

                <TextField
                  label="Prestashop API URL"
                  value={apiUrl}
                  onChange={(v) => {
                    setApiUrl(v)
                    if (fieldErrors.api_url) setFieldErrors((s) => ({ ...s, api_url: undefined }))
                  }}
                  error={Array.isArray(fieldErrors.api_url) ? fieldErrors.api_url[0] : undefined}
                  autoComplete="off"
                />
                <TextField
                  label={apiKeySaved && !editingApiKey ? 'Prestashop Webservice key (saved)' : 'Prestashop Webservice key'}
                  value={apiKeySaved && !editingApiKey ? '••••••••••••••••' : apiKey}
                  readOnly={apiKeySaved && !editingApiKey}
                  onChange={(v) => {
                    setApiKey(v)
                    if (fieldErrors.api_key) setFieldErrors((s) => ({ ...s, api_key: undefined }))
                  }}
                  error={Array.isArray(fieldErrors.api_key) ? fieldErrors.api_key[0] : undefined}
                  type={apiKeySaved && !editingApiKey ? 'password' : showApiKey ? 'text' : 'password'}
                  autoComplete="off"
                  connectedRight={
                    apiKeySaved && !editingApiKey ? (
                      <ButtonGroup>
                        <Button
                          size="slim"
                          icon={ViewIcon}
                          accessibilityLabel="Reveal API key"
                          onClick={() => setToast({ content: 'Saved API keys are not displayed. Click Change to enter a new key.', error: true })}
                        />
                        <Button
                          size="slim"
                          onClick={() => {
                            setEditingApiKey(true)
                            setShowApiKey(false)
                            setApiKey('')
                          }}
                        >
                          Change
                        </Button>
                      </ButtonGroup>
                    ) : (
                      <Button
                        size="slim"
                        icon={ViewIcon}
                        accessibilityLabel={showApiKey ? 'Hide API key' : 'Show API key'}
                        onClick={() => setShowApiKey((s) => !s)}
                      />
                    )
                  }
                />
                <Checkbox
                  label="Enable Prestashop debug mode"
                  checked={debugMode}
                  onChange={setDebugMode}
                />

                <InlineStack gap="300" align="start" blockAlign="center">
                  <Button
                    variant="primary"
                    loading={saveConnection.isPending}
                    onClick={() => {
                      const payload = { api_url: apiUrl, debug_mode: debugMode }
                      if (!apiKeySaved || editingApiKey) {
                        payload.api_key = apiKey
                      }
                      saveConnection.mutate(payload)
                    }}
                  >
                    Save connection
                  </Button>
                  {connectionQuery.isFetching ? <Spinner size="small" /> : null}
                  <Text as="span">Status: {connected ? 'Connected' : 'Not connected'}</Text>
                </InlineStack>

                {connected && (
                  <Box paddingBlockStart="300">
                    <InlineStack gap="300" align="end" blockAlign="center">
                      <Button variant="primary" onClick={() => setWizardStep(1)}>
                        Next: Shop Location
                      </Button>
                    </InlineStack>
                  </Box>
                )}
              </BlockStack>
            </Card>
          </Layout.Section>
        )}

        {/* Step 1: Location */}
        {wizardStep === 1 && (
          <Layout.Section>
            <Card roundedAbove="sm">
              <BlockStack gap="400">
                <Text variant="headingMd" as="h2">
                  Step 2: Select Location
                </Text>
                <Select
                  label="Location"
                  options={locationOptions}
                  value={locationGid}
                  onChange={setLocationGid}
                  disabled={locationsQuery.isLoading}
                />
                {locationsQuery.isError ? (
                  <Banner status="critical" title="Failed to load locations">
                    <p>{locationsQuery.error?.message || 'Could not fetch Shopify locations.'}</p>
                    <Box paddingBlockStart="200">
                      <Button onClick={() => locationsQuery.refetch()}>Retry</Button>
                    </Box>
                  </Banner>
                ) : null}

                {!locationsQuery.isLoading && !locationsQuery.isError && Array.isArray(locations) && locations.length === 0 ? (
                  <Banner status="warning" title="No locations found">
                    <p>
                      Your store returned no locations. Make sure you have at least one location in Shopify (Settings → Locations) and that the app
                      has permission to read inventory.
                    </p>
                    <Box paddingBlockStart="200">
                      <Button onClick={() => locationsQuery.refetch()}>Retry</Button>
                    </Box>
                  </Banner>
                ) : null}

                <Divider />

                <LanguageSelectionCard
                  api={api}
                  languageConfig={connectionQuery.data?.language_config || []}
                  saving={saveConnection.isPending}
                  onSave={(langConfig) => {
                    saveConnection.mutate({
                      api_url: apiUrl,
                      debug_mode: debugMode,
                      language_config: langConfig,
                    })
                  }}
                />

                <InlineStack gap="300" align="space-between" blockAlign="center">
                  <Button variant="secondary" onClick={() => setWizardStep(0)}>
                    Previous
                  </Button>
                  {locationGid && (
                    <Button variant="primary" onClick={() => setWizardStep(2)}>
                      Next
                    </Button>
                  )}
                </InlineStack>
              </BlockStack>
            </Card>
          </Layout.Section>
        )}

        {/* Step 2: Assignments */}
        {wizardStep === 2 && (
          <Layout.Section>
            <Card>
              <BlockStack gap="400">
                <InlineStack gap="300" align="space-between" blockAlign="center">
                  <BlockStack gap="100">
                    <Text as="h2" variant="headingMd">
                      Step 3: Assignments
                    </Text>
                    <Text as="p" tone="subdued">
                      Map Prestashop values to Shopify equivalents. Applied during migration.
                    </Text>
                  </BlockStack>
                  {stateMappingDirty ? (
                    <Badge tone="attention">Unsaved changes</Badge>
                  ) : (
                    <Badge tone="success">Saved</Badge>
                  )}
                </InlineStack>

                {stateMappingQuery.isLoading ? (
                  <InlineStack gap="200" align="start" blockAlign="center">
                    <Spinner size="small" />
                    <Text as="span" tone="subdued">Loading state mappings…</Text>
                  </InlineStack>
                ) : stateMappings && stateMappingOptions ? (
                  <BlockStack gap="400">
                    {/* Custom tab bar matching wizard style */}
                    <div style={{
                      display: 'flex',
                      gap: '0',
                      background: 'var(--p-color-bg-surface-secondary)',
                      borderRadius: '10px',
                      padding: '4px',
                      border: '1px solid var(--p-color-border-subdued)',
                      flexWrap: 'wrap',
                    }}>
                      {[
                        'Payment Methods',
                        'Shipping Methods',
                        'Salutations',
                        'Order Statuses',
                      ].map((label, idx) => (
                        <button
                          key={idx}
                          onClick={() => setStateMappingTab(idx)}
                          style={{
                            flex: '1 1 auto',
                            padding: '8px 14px',
                            border: 'none',
                            background: stateMappingTab === idx ? '#29b6f6' : 'transparent',
                            color: stateMappingTab === idx ? 'white' : 'var(--p-color-text)',
                            borderRadius: '7px',
                            cursor: 'pointer',
                            fontSize: '13px',
                            fontWeight: stateMappingTab === idx ? '600' : '400',
                            transition: 'all 0.2s ease',
                            whiteSpace: 'nowrap',
                            boxShadow: stateMappingTab === idx ? '0 2px 6px rgba(41,182,246,0.25)' : 'none',
                          }}
                          onMouseEnter={(e) => {
                            if (stateMappingTab !== idx) e.currentTarget.style.background = 'var(--p-color-bg-surface-hover)'
                          }}
                          onMouseLeave={(e) => {
                            if (stateMappingTab !== idx) e.currentTarget.style.background = 'transparent'
                          }}
                        >
                          {label}
                        </button>
                      ))}
                    </div>

                    {/* Header row */}
                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', padding: '10px 12px', background: 'var(--p-color-bg-surface-secondary)', borderRadius: '8px' }}>
                      <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Previous value</Text>
                      <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">New assignment</Text>
                    </div>

                    {stateMappingTab === 0 && (
                      <BlockStack gap="0">
                        {Object.entries(stateMappings.payment_methods || {}).length === 0 ? (
                          <Box padding="400">
                            <BlockStack gap="200">
                              <Text as="p" tone="subdued">No Prestashop payment methods found yet.</Text>
                              <Text as="p" tone="subdued">Payment method names are auto-discovered from your Prestashop orders during migration. Run an order preview to populate this list.</Text>
                            </BlockStack>
                          </Box>
                        ) : (
                          Object.entries(stateMappings.payment_methods || {}).map(([psMethod, sfMethod], idx) => (
                            <div key={psMethod} className="mapping-row" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', alignItems: 'center', padding: '10px 12px', borderBottom: '1px solid var(--p-color-border-subdued)', background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)' }}>
                              <div>
                                <Text as="span" variant="bodyMd" fontWeight="medium">{psMethod}</Text>
                              </div>
                              <Select
                                label="" labelHidden
                                options={(stateMappingOptions.payment_methods || []).map(o => ({ label: o.label, value: o.value }))}
                                value={sfMethod}
                                onChange={(val) => {
                                  setStateMappings(prev => ({ ...prev, payment_methods: { ...prev.payment_methods, [psMethod]: val } }))
                                  setStateMappingDirty(true)
                                }}
                              />
                            </div>
                          ))
                        )}
                      </BlockStack>
                    )}

                    {stateMappingTab === 1 && (
                      <BlockStack gap="0">
                        {Object.entries(stateMappings.shipping_methods || {}).length === 0 ? (
                          <Box padding="400">
                            <BlockStack gap="200">
                              <Text as="p" tone="subdued">No Prestashop shipping methods found yet.</Text>
                              <Text as="p" tone="subdued">Shipping method names are auto-discovered from your Prestashop orders during migration. Run an order preview to populate this list.</Text>
                            </BlockStack>
                          </Box>
                        ) : (
                          Object.entries(stateMappings.shipping_methods || {}).map(([psMethod, sfMethod], idx) => (
                            <div key={psMethod} className="mapping-row" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', alignItems: 'center', padding: '10px 12px', borderBottom: '1px solid var(--p-color-border-subdued)', background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)' }}>
                              <div>
                                <Text as="span" variant="bodyMd" fontWeight="medium">{psMethod}</Text>
                              </div>
                              <Select
                                label="" labelHidden
                                options={(stateMappingOptions.shipping_methods || []).map(o => ({ label: o.label, value: o.value }))}
                                value={sfMethod}
                                onChange={(val) => {
                                  setStateMappings(prev => ({ ...prev, shipping_methods: { ...prev.shipping_methods, [psMethod]: val } }))
                                  setStateMappingDirty(true)
                                }}
                              />
                            </div>
                          ))
                        )}
                      </BlockStack>
                    )}

                    {stateMappingTab === 2 && (
                      <BlockStack gap="0">
                        {Object.entries(stateMappings.salutations || {}).length === 0 ? (
                          <Box padding="400">
                            <Text as="p" tone="subdued">No salutations configured. Add salutation mappings via the Prestashop API or contact support.</Text>
                          </Box>
                        ) : (
                          Object.entries(stateMappings.salutations || {}).map(([psSalutation, sfSalutation], idx) => (
                            <div key={psSalutation} className="mapping-row" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', alignItems: 'center', padding: '10px 12px', borderBottom: '1px solid var(--p-color-border-subdued)', background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)' }}>
                              <div>
                                <Text as="span" variant="bodyMd" fontWeight="medium">
                                  {psSalutation.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase())}
                                </Text>
                                {'  '}
                                <Text as="span" variant="bodySm" tone="subdued">({psSalutation})</Text>
                              </div>
                              <Select
                                label="" labelHidden
                                options={(stateMappingOptions.salutations || []).map(o => ({ label: o.label, value: o.value }))}
                                value={sfSalutation}
                                onChange={(val) => {
                                  setStateMappings(prev => ({ ...prev, salutations: { ...prev.salutations, [psSalutation]: val } }))
                                  setStateMappingDirty(true)
                                }}
                              />
                            </div>
                          ))
                        )}
                      </BlockStack>
                    )}

                    {stateMappingTab === 3 && (
                      <BlockStack gap="0">
                        {orderStatusMappingQuery.isLoading ? (
                          <Box padding="400">
                            <InlineStack gap="200" align="start" blockAlign="center">
                              <Spinner size="small" />
                              <Text as="span" tone="subdued">Loading PrestaShop order statuses…</Text>
                            </InlineStack>
                          </Box>
                        ) : orderStatusMappingQuery.isError ? (
                          <Box padding="400">
                            <BlockStack gap="200">
                              <Text as="p" tone="critical">Failed to load order statuses</Text>
                              <Text as="p" tone="subdued">{(orderStatusMappingQuery.error && orderStatusMappingQuery.error.message) || 'Unknown error'}</Text>
                            </BlockStack>
                          </Box>
                        ) : orderStatusMappingQuery.data?.fetch_error ? (
                          <Box padding="400">
                            <BlockStack gap="200">
                              <Text as="p" tone="warning">Could not connect to PrestaShop. Using saved mappings only.</Text>
                              <Text as="p" tone="subdued">{orderStatusMappingQuery.data.fetch_error}</Text>
                            </BlockStack>
                          </Box>
                        ) : !orderStatusMappings || orderStatusMappings.length === 0 ? (
                          <Box padding="400">
                            <BlockStack gap="200">
                              <Text as="p" tone="subdued">No PrestaShop order statuses found.</Text>
                              <Text as="p" tone="subdued">Ensure your PrestaShop connection is configured and the API is accessible.</Text>
                            </BlockStack>
                          </Box>
                        ) : (
                          <BlockStack gap="0">
                            <div style={{ display: 'grid', gridTemplateColumns: '2fr 1fr 1fr 1fr', gap: '8px', padding: '10px 12px', background: 'var(--p-color-bg-surface-secondary)', borderRadius: '8px', marginBottom: '4px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">PrestaShop Order Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Financial Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Fulfillment Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Order Status</Text>
                            </div>
                            {orderStatusMappings.map((item, idx) => (
                              <div key={item.prestashop_state_id + '-' + idx} className="mapping-row" style={{
                                display: 'grid', gridTemplateColumns: '2fr 1fr 1fr 1fr', gap: '8px', alignItems: 'center',
                                padding: '8px 12px', borderBottom: '1px solid var(--p-color-border-subdued)',
                                background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)'
                              }}>
                                <Text as="span" variant="bodyMd" fontWeight="medium">{item.prestashop_state_name}</Text>
                                <Select
                                  label="" labelHidden
                                  options={(orderStatusOptions?.financial_status || []).map(o => ({ label: o.label, value: o.value }))}
                                  value={item.shopify_financial_status}
                                  onChange={(val) => {
                                    setOrderStatusMappings(prev => prev.map(m => m.prestashop_state_id === item.prestashop_state_id ? { ...m, shopify_financial_status: val } : m))
                                    setOrderStatusMappingDirty(true)
                                  }}
                                />
                                <Select
                                  label="" labelHidden
                                  options={(orderStatusOptions?.fulfillment_status || []).map(o => ({ label: o.label, value: o.value }))}
                                  value={item.shopify_fulfillment_status}
                                  onChange={(val) => {
                                    setOrderStatusMappings(prev => prev.map(m => m.prestashop_state_id === item.prestashop_state_id ? { ...m, shopify_fulfillment_status: val } : m))
                                    setOrderStatusMappingDirty(true)
                                  }}
                                />
                                <Select
                                  label="" labelHidden
                                  options={(orderStatusOptions?.order_status || []).map(o => ({ label: o.label, value: o.value }))}
                                  value={item.shopify_order_status}
                                  onChange={(val) => {
                                    setOrderStatusMappings(prev => prev.map(m => m.prestashop_state_id === item.prestashop_state_id ? { ...m, shopify_order_status: val } : m))
                                    setOrderStatusMappingDirty(true)
                                  }}
                                />
                              </div>
                            ))}
                          </BlockStack>
                        )}
                      </BlockStack>
                    )}

                    <Divider />

                    {stateMappingTab === 3 ? (
                      <InlineStack gap="300" align="start" blockAlign="center">
                        <Button
                          variant="primary"
                          loading={saveOrderStatusMappings.isPending}
                          disabled={!orderStatusMappingDirty}
                          onClick={() => saveOrderStatusMappings.mutate({ mappings: orderStatusMappings })}
                        >
                          Save order status mappings
                        </Button>
                        <Button
                          variant="secondary"
                          disabled={!orderStatusMappingDirty || saveOrderStatusMappings.isPending}
                          onClick={() => {
                            const data = orderStatusMappingQuery.data
                            if (data?.mappings) {
                              setOrderStatusMappings(JSON.parse(JSON.stringify(data.mappings)))
                              setOrderStatusMappingDirty(false)
                            }
                          }}
                        >
                          Reset to saved
                        </Button>
                        {orderStatusMappingQuery.isFetching ? <Spinner size="small" /> : null}
                      </InlineStack>
                    ) : (
                      <InlineStack gap="300" align="start" blockAlign="center">
                        <Button
                          variant="primary"
                          loading={saveStateMappings.isPending}
                          disabled={!stateMappingDirty}
                          onClick={() => saveStateMappings.mutate({ mappings: stateMappings })}
                        >
                          Save mappings
                        </Button>
                        <Button
                          variant="secondary"
                          disabled={!stateMappingDirty || saveStateMappings.isPending}
                          onClick={() => {
                            const data = stateMappingQuery.data
                            if (data?.mappings) {
                              setStateMappings(JSON.parse(JSON.stringify(data.mappings)))
                              setStateMappingDirty(false)
                            }
                          }}
                        >
                          Reset to saved
                        </Button>
                        {stateMappingQuery.isFetching ? <Spinner size="small" /> : null}
                      </InlineStack>
                    )}

                    <Banner tone="info">
                      <p>Changes take effect on the next migration run. Values not listed here use the default fallback logic.</p>
                    </Banner>

                    <InlineStack gap="300" align="space-between" blockAlign="center">
                      <Button variant="secondary" onClick={() => setWizardStep(1)}>
                        Previous
                      </Button>
                      <Button variant="primary" onClick={() => setWizardStep(3)}>
                        Next
                      </Button>
                    </InlineStack>
                  </BlockStack>
                ) : (
                  <Banner tone="warning">
                    <p>Connect Prestashop first to load assignments.</p>
                  </Banner>
                )}
              </BlockStack>
            </Card>
          </Layout.Section>
        )}

        {/* Step 3: Migration Cards */}
        {wizardStep === 3 && (
          <>
            <Layout.Section>
              <Card>
                <BlockStack gap="300">
                  <Text as="h2" variant="headingMd">
                    Step 4: Run Migrations
                  </Text>
                  <Text as="p" tone="subdued">
                    Complete the setup steps above before starting migrations. You can run migrations in any order.
                  </Text>
                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button variant="secondary" onClick={() => setWizardStep(2)}>
                      Previous
                    </Button>
                  </InlineStack>
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      4) Migrate brands / suppliers (vendors)
                    </Text>
                    <InlineStack gap="200">
                      {manufacturerRun?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(manufacturerRun)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>
                  <Text as="p" tone="subdued">
                    Import PrestaShop brands & suppliers first. Product migration uses these as Shopify vendor names.
                  </Text>

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewManufacturerMigration.isPending}
                      disabled={!connected || !workerOnline || isManufacturerRunning}
                      onClick={() => {
                        setManufacturerPreview(null)
                        previewManufacturerMigration.mutate({ limit: 10, page: 1 })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    <Tooltip content="Import PrestaShop manufacturers as Shopify vendors.">
                      <Button
                        variant="primary"
                        disabled={!connected || !workerOnline || isManufacturerRunning}
                        loading={startManufacturerMigration.isPending || isManufacturerRunning}
                        onClick={() => startManufacturerMigration.mutate()}
                      >
                        Start brand/supplier migration
                      </Button>
                    </Tooltip>
                    <Button
                      variant="secondary"
                      disabled={!isManufacturerRunning}
                      loading={cancelManufacturerMigration.isPending}
                      onClick={() => cancelManufacturerMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  {manufacturerPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total brands/suppliers in PrestaShop: <Text as="span" fontWeight="semibold">{manufacturerPreview.total ?? '-'}</Text></Text>
                        {manufacturerPreviewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: '80px 1fr 1fr', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">ID</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Name</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Shopify vendor</Text>
                            </div>
                            {manufacturerPreviewItems.map((it, idx) => (
                              <div key={it.source_id} style={{
                                display: 'grid',
                                gridTemplateColumns: '80px 1fr 1fr',
                                gap: '8px',
                                alignItems: 'center',
                                padding: '8px 10px',
                                borderBottom: idx < manufacturerPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                              }}>
                                <Text as="span" variant="bodySm" tone="subdued">#{it.source_id}</Text>
                                <Text as="span" variant="bodyMd" fontWeight="semibold">{it.name || '—'}</Text>
                                <Text as="span" variant="bodySm">{it.vendor || '—'}</Text>
                              </div>
                            ))}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No brands/suppliers found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  {manufacturerRun ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="200">
                        <Text as="h3" variant="headingSm">
                          Status
                        </Text>
                        <Text as="p">Run: #{manufacturerRun.id}</Text>
                        <Text as="p">State: {manufacturerRun.status}</Text>
                        {manufacturerDurationLabel ? (
                          <Text as="p">
                            {isManufacturerRunning ? 'Elapsed: ' : 'Total time: '}
                            {manufacturerDurationLabel}
                          </Text>
                        ) : null}
                        <Text as="p">Processed: {manufacturerRun.processed ?? 0}</Text>
                        <Text as="p">Succeeded: {manufacturerRun.succeeded ?? 0}</Text>
                        <Text as="p">Failed: {manufacturerRun.failed ?? 0}</Text>
                        <Text as="p">Skipped: {manufacturerSkippedCount}</Text>

                        {manufacturerRecentFailedItems.length > 0 ? (
                          <Box paddingBlockStart="200">
                            <Text as="h4" variant="headingSm">
                              Recent failures
                            </Text>
                            <List type="bullet">
                              {manufacturerRecentFailedItems.map((it) => (
                                <List.Item key={it.id}>
                                  <Text as="span" fontWeight="semibold">
                                    {it.source_id}
                                  </Text>
                                  <Text as="span">
                                    {' '}
                                    — {it.error_message || 'Failed'}
                                  </Text>
                                </List.Item>
                              ))}
                            </List>
                          </Box>
                        ) : null}
                      </BlockStack>
                    </Card>
                  ) : null}
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      5) Migrate products + variants
                    </Text>
                    <InlineStack gap="200">
                      {run?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(run)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>

                  <Box
                    background="bg-surface-secondary"
                    borderWidth="025"
                    borderColor="border"
                    borderRadius="200"
                    padding="400"
                  >
                    <BlockStack gap="200">
                      <InlineStack align="space-between" blockAlign="center">
                        <InlineStack gap="200" blockAlign="center">
                          <Text as="span" variant="headingSm">Virtual Products Migration Setup</Text>
                          <Badge tone="info">Optional</Badge>
                        </InlineStack>
                        <Button
                          variant="plain"
                          onClick={() => setVirtualSetupOpen(o => !o)}
                          ariaExpanded={virtualSetupOpen}
                          ariaControls="virtual-setup-collapsible"
                        >
                          {virtualSetupOpen ? 'Hide' : 'Show setup'}
                        </Button>
                      </InlineStack>
                      <Collapsible
                        open={virtualSetupOpen}
                        id="virtual-setup-collapsible"
                        transition={{ duration: '200ms', timingFunction: 'ease-in-out' }}
                      >
                        <BlockStack gap="200">
                          <Text as="p" tone="subdued">
                            PrestaShop restricts remote access to downloadable product files by default. If your store has virtual or downloadable products, you must add a bridge script to your PrestaShop server.
                          </Text>
                          <Text as="p" tone="subdued">
                            Click below to download the bridge script, then upload it to your PrestaShop root directory (the same folder that contains index.php):
                          </Text>
                          <InlineStack gap="200">
                            <Button onClick={handleDownloadBridgeScript}>
                              Download ict-bridge.php
                            </Button>
                          </InlineStack>
                        </BlockStack>
                      </Collapsible>
                    </BlockStack>
                  </Box>

                  <Box paddingBlockStart="200" paddingBlockEnd="200">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">Virtual Products Options</Text>
                      <Text as="p" tone="subdued">
                        Select how virtual/downloadable products should be handled. If neither option is selected, virtual products will be skipped during migration.
                      </Text>
                      <InlineStack gap="400">
                        <Checkbox
                          label="Migrate with bridge script (downloads files)"
                          checked={virtualMigrateWithScript}
                          onChange={handleToggleMigrateWithScript}
                        />
                        <Checkbox
                          label="Migrate manually (creates products without files)"
                          checked={virtualMigrateManually}
                          onChange={handleToggleMigrateManually}
                        />
                      </InlineStack>
                    </BlockStack>
                  </Box>

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewMigration.isPending}
                      disabled={!connected || !workerOnline || !locationGid || isRunning}
                      onClick={() => {
                        setPreview(null)
                        previewMigration.mutate({
                          location_gid: locationGid,
                          limit: 10,
                          page: 1,
                          include_payload: false,
                          virtual_products_mode: virtualMigrateWithScript ? 'script' : (virtualMigrateManually ? 'manual' : 'skip'),
                          prestashop_shop_id: null,
                        })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    {!locationGid ? <Text as="span" tone="subdued">Select a location to enable preview</Text> : null}
                    <Tooltip content="Migrate all products from PrestaShop.">
                      <Button
                        variant="primary"
                        disabled={!canStart}
                        loading={startMigration.isPending || isRunning}
                        onClick={() => setConfirmStartOpen(true)}
                      >
                        Start migration
                      </Button>
                    </Tooltip>
                    <Tooltip content="Migrate products created after a date or within a date range.">
                      <Button
                        variant="secondary"
                        disabled={!canStartProductFiltered}
                        loading={startFilteredProductMigration.isPending || isRunning}
                        onClick={() => {
                          setProductFilteredPreview(null)
                          setProductFilteredModalOpen(true)
                        }}
                      >
                        Migrate By Date
                      </Button>
                    </Tooltip>
                    <Button variant="secondary" disabled={!isRunning} loading={cancelMigration.isPending} onClick={() => cancelMigration.mutate()}>
                      Cancel
                    </Button>
                  </InlineStack>

                  {/* Migrate By Date modal */}
                  <Modal
                    open={productFilteredModalOpen}
                    onClose={() => setProductFilteredModalOpen(false)}
                    title="Migrate products by created date"
                    primaryAction={{
                      content: 'Preview filtered products',
                      onAction: () => {
                        setProductFilteredPreview(null)
                        previewFilteredProductMigration.mutate({
                          mode: productDateMode,
                          after: productAfterDate || null,
                          before: productBeforeDate || null,
                          location_gid: locationGid,
                          limit: 10,
                          page: 1,
                          prestashop_shop_id: null,
                        })
                      },
                    }}
                    secondaryActions={[{ content: 'Close', onAction: () => setProductFilteredModalOpen(false) }]}
                  >
                    <Modal.Section>
                      <BlockStack gap="300">
                        <Select
                          label="Filter mode"
                          options={[
                            { label: 'After a date', value: 'after' },
                            { label: 'Between two dates', value: 'between' },
                          ]}
                          value={productDateMode}
                          onChange={(v) => setProductDateMode(v)}
                        />
                        {(productDateMode === 'after' || productDateMode === 'between') ? (
                          <Box onClick={() => productAfterInputRef.current?.showPicker?.()} onFocusCapture={() => productAfterInputRef.current?.showPicker?.()}>
                            <TextField
                              label="After (YYYY-MM-DD)"
                              type="date"
                              value={productAfterDate}
                              onChange={(v) => setProductAfterDate(v)}
                              inputRef={productAfterInputRef}
                              autoComplete="off"
                            />
                          </Box>
                        ) : null}
                        {productDateMode === 'between' ? (
                          <Box onClick={() => productBeforeInputRef.current?.showPicker?.()} onFocusCapture={() => productBeforeInputRef.current?.showPicker?.()}>
                            <TextField
                              label="Before (YYYY-MM-DD)"
                              type="date"
                              value={productBeforeDate}
                              onChange={(v) => setProductBeforeDate(v)}
                              inputRef={productBeforeInputRef}
                              autoComplete="off"
                            />
                          </Box>
                        ) : null}
                        {previewFilteredProductMigration.isPending ? (
                          <InlineStack gap="200" align="start" blockAlign="center">
                            <Spinner size="small" />
                            <Text as="span">Fetching total…</Text>
                          </InlineStack>
                        ) : null}
                        {productFilteredPreviewTotal != null ? (
                          <Banner status="info" title="Filtered total">
                            <p>Total products matching filter (PrestaShop): {productFilteredPreviewTotal}</p>
                          </Banner>
                        ) : null}
                        <Button
                          variant="primary"
                          disabled={productFilteredPreviewTotal == null || productFilteredPreviewTotal <= 0}
                          onClick={() => setConfirmProductFilteredStartOpen(true)}
                        >
                          Continue to start filtered migration
                        </Button>
                      </BlockStack>
                    </Modal.Section>
                  </Modal>

                  {/* Confirm filtered start modal */}
                  <Modal
                    open={confirmProductFilteredStartOpen}
                    onClose={() => setConfirmProductFilteredStartOpen(false)}
                    title="Start filtered product migration?"
                    primaryAction={{
                      content: 'Start filtered migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmProductFilteredStartOpen(false)
                        setProductFilteredModalOpen(false)
                        startFilteredProductMigration.mutate({
                          mode: productDateMode,
                          after: productAfterDate || null,
                          before: productBeforeDate || null,
                          location_gid: locationGid,
                          virtual_products_mode: virtualMigrateWithScript ? 'script' : (virtualMigrateManually ? 'manual' : 'skip'),
                          prestashop_shop_id: null,
                        })
                      },
                    }}
                    secondaryActions={[{ content: 'Cancel', onAction: () => setConfirmProductFilteredStartOpen(false) }]}
                  >
                    <Modal.Section>
                      <Text as="p">This will migrate products that match your date filter.</Text>
                      {productFilteredPreviewTotal != null ? (
                        <Box paddingBlockStart="200">
                          <Text as="p" tone="subdued">Matching products (PrestaShop): {productFilteredPreviewTotal}</Text>
                        </Box>
                      ) : null}
                    </Modal.Section>
                  </Modal>

                  {isFinishedSuccess ? (
                    <Banner status="success" title="Migration completed">
                      <p>
                        Migrated {run.succeeded} products successfully. You can now review them in Shopify Admin.
                      </p>
                    </Banner>
                  ) : null}

                  {isFinishedNoChanges ? (
                    <Banner status="info" title="No changes detected">
                      <p>
                        This run checked {skippedCount} products and skipped them because the mapped data is unchanged.
                      </p>
                    </Banner>
                  ) : null}

                  {preview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total products in PrestaShop: <Text as="span" fontWeight="semibold">{preview.total ?? '-'}</Text>{preview.page != null ? <> · Page <Text as="span" fontWeight="semibold">{preview.page}</Text></> : null}</Text>

                        {previewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: 'auto 1.6fr 100px 100px 90px 110px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Title</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Vendor</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Variants</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Media</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Details</Text>
                            </div>
                            {previewItems.map((it, idx) => {
                              const issues = Array.isArray(it?.issues) ? it.issues : []
                              const sample = Array.isArray(it?.child_sample) ? it.child_sample : []
                              const cats = Array.isArray(it?.categories) ? it.categories : []
                              const vSample = it?.variant_sample && typeof it.variant_sample === 'object' ? it.variant_sample : null
                              const changes = Array.isArray(it?.changes) ? it.changes : []
                              const changeStatus = it?.change_status || 'new'
                              const expanded = expandedProductPreviewId === it.source_id
                              const hasDetails = sample.length > 0 || vSample || cats.length > 0 || issues.length > 0 || (changeStatus === 'updated' && changes.length > 0)
                              return (
                                <div key={it.source_id} style={{
                                  borderBottom: idx < previewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                  background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                                }}>
                                  <div style={{
                                    display: 'grid',
                                    gridTemplateColumns: 'auto 1.6fr 100px 100px 90px 110px',
                                    gap: '8px',
                                    alignItems: 'center',
                                    padding: '8px 10px',
                                  }}>
                                    <InlineStack gap="100">
                                      {changeStatus === 'new'
                                        ? <Badge tone="info">New</Badge>
                                        : changeStatus === 'updated'
                                          ? <Badge tone="warning">Updated</Badge>
                                          : <Badge>Unchanged</Badge>}
                                      {it.ps_product_type === 'pack' ? <Badge tone="attention">Pack</Badge> : null}
                                      {it.ps_product_type === 'virtual' ? <Badge tone="new">Virtual</Badge> : null}
                                    </InlineStack>
                                    <BlockStack gap="0">
                                      <Text as="span" fontWeight="semibold" variant="bodyMd">{it.title || '—'}</Text>
                                      <Text as="span" tone="subdued" variant="bodySm">#{it.source_id} · {it.product_type || 'simple'}</Text>
                                    </BlockStack>
                                    <Text as="span" variant="bodySm">{it.vendor || '—'}</Text>
                                    <Text as="span" variant="bodySm">
                                      {it.variant_count ?? 0}
                                      {it.expected_variant_count != null ? <Text as="span" tone="subdued" variant="bodySm"> / {it.expected_variant_count}</Text> : null}
                                    </Text>
                                    <Text as="span" variant="bodySm">{it.media_count ?? 0}{it.has_cover ? ' ★' : ''}</Text>
                                    {hasDetails ? (
                                      <Button
                                        size="micro"
                                        onClick={() => setExpandedProductPreviewId((prev) => (prev === it.source_id ? null : it.source_id))}
                                      >
                                        {expanded ? 'Hide' : 'Show'}
                                      </Button>
                                    ) : (
                                      <Text as="span" tone="subdued" variant="bodySm">—</Text>
                                    )}
                                  </div>
                                  {expanded && hasDetails ? (
                                    <Box padding="300" paddingBlockStart="100">
                                      <BlockStack gap="150">
                                        <Text as="p" tone="subdued" variant="bodySm">
                                          PrestaShop children: {it.prestashop_child_count ?? '-'} · SEO: {it.seo_present ? 'Yes' : 'No'} · Categories: {cats.length}
                                        </Text>
                                        {vSample ? (
                                          <Text as="p" tone="subdued" variant="bodySm">
                                            Variant sample — SKU: {vSample.sku || '-'}; Price: {vSample.price || '-'}; Qty: {vSample.qty ?? '-'}; Weight: {vSample.weight ?? '-'}
                                          </Text>
                                        ) : null}
                                        {sample.length > 0 ? (
                                          <Text as="p" tone="subdued" variant="bodySm">
                                            Sample variants: {sample.map((s) => s?.sku || s?.id).filter(Boolean).join(', ')}
                                          </Text>
                                        ) : null}
                                        {changeStatus === 'updated' && changes.length > 0 ? (
                                          <Text as="p" tone="warning" variant="bodySm">
                                            Changes detected: {changes.join(' · ')}
                                          </Text>
                                        ) : null}
                                        {issues.length > 0 ? (
                                          <Text as="p" tone="critical" variant="bodySm">
                                            Issues: {issues.join(' | ')}
                                          </Text>
                                        ) : null}
                                      </BlockStack>
                                    </Box>
                                  ) : null}
                                </div>
                              )
                            })}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No products found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  <Modal
                    open={confirmStartOpen}
                    onClose={() => setConfirmStartOpen(false)}
                    title="Ready to start migration?"
                    primaryAction={{
                      content: 'Start migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmStartOpen(false)
                        startMigration.mutate()
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Cancel',
                        onAction: () => setConfirmStartOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <Text as="p">
                        We’ll start syncing your PrestaShop catalog into Shopify (products, variants, inventory, images, and collections).
                      </Text>
                      <Box paddingBlockStart="200">
                        <Text as="p" tone="subdued">
                          Before you continue, we recommend:
                        </Text>
                        <Box paddingBlockStart="100">
                          <List type="bullet">
                            <List.Item>Run <Text as="span" fontWeight="semibold">Preview (dry run)</Text> to review counts and key fields.</List.Item>
                            <List.Item>Export your current Shopify products CSV (Products → Export) as a baseline.</List.Item>
                          </List>
                        </Box>
                        <Box paddingBlockStart="200">
                          <Text as="p" tone="subdued">
                            You can safely cancel the migration while it’s running from this screen.
                          </Text>
                        </Box>
                      </Box>
                    </Modal.Section>
                  </Modal>

                  <Card background="bg-surface-secondary">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">
                        Status
                      </Text>
                      <Text as="p">Run: {run ? `#${run.id}` : '-'}</Text>
                      <Text as="p">State: {run ? run.status : '-'}</Text>
                      {durationLabel ? (
                        <Text as="p">
                          {isRunning ? 'Elapsed: ' : 'Total time: '}
                          {durationLabel}
                        </Text>
                      ) : null}
                      <Text as="p">Processed: {run ? run.processed : 0}</Text>
                      <Text as="p">Succeeded: {run ? run.succeeded : 0}</Text>
                      <Text as="p">Failed: {run ? run.failed : 0}</Text>
                      {run ? <Text as="p">Skipped: {skippedCount}</Text> : null}

                      {recentFailedItems.length > 0 ? (
                        <Box paddingBlockStart="200">
                          <Text as="h4" variant="headingSm">
                            Recent failures
                          </Text>
                          <List type="bullet">
                            {recentFailedItems.map((it) => (
                              <List.Item key={it.id}>
                                <Text as="span" fontWeight="semibold">
                                  {it.source_id}
                                </Text>
                                <Text as="span">
                                  {' '}
                                  —
                                  {(() => {
                                    const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                                    const shopifyErrMsg = ctx?.errors?.[0]?.message || ctx?.errors?.[0]?.error || null
                                    const userErrMsg = ctx?.userErrors?.[0]?.message || null
                                    return shopifyErrMsg || userErrMsg || it.error_message || 'Failed'
                                  })()}
                                </Text>
                              </List.Item>
                            ))}
                          </List>
                        </Box>
                      ) : null}
                    </BlockStack>
                  </Card>
                </BlockStack>
              </Card>
            </Layout.Section>


            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      6) Migrate categories (collections)
                    </Text>
                    <InlineStack gap="200">
                      {categoryRun?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(categoryRun)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>
                  <Text as="p" tone="subdued">
                    Import PrestaShop categories as Shopify collections. Product migration uses these to organise products by category.
                  </Text>

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewCategoryMigration.isPending}
                      disabled={!connected || !workerOnline || isCategoryRunning}
                      onClick={() => {
                        setCategoryPreview(null)
                        previewCategoryMigration.mutate({ limit: 10, page: 1 })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    <Tooltip content="Import PrestaShop categories as Shopify collections.">
                      <Button
                        variant="primary"
                        disabled={!connected || !workerOnline || isCategoryRunning}
                        loading={startCategoryMigration.isPending || isCategoryRunning}
                        onClick={() => startCategoryMigration.mutate()}
                      >
                        Start category migration
                      </Button>
                    </Tooltip>
                    <Button
                      variant="secondary"
                      disabled={!isCategoryRunning}
                      loading={cancelCategoryMigration.isPending}
                      onClick={() => cancelCategoryMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  {categoryPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total categories in PrestaShop: <Text as="span" fontWeight="semibold">{categoryPreview.total ?? '-'}</Text></Text>
                        {categoryPreviewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: 'auto 1fr 100px 90px 110px 110px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Name</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">PS status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">SEO</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Description</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Cover image</Text>
                            </div>
                            {categoryPreviewItems.map((it, idx) => {
                              const isActive = String(it.status).toLowerCase() === '1' || String(it.status).toLowerCase() === 'active' || it.status === true
                              return (
                                <div key={it.source_id} style={{
                                  display: 'grid',
                                  gridTemplateColumns: 'auto 1fr 100px 90px 110px 110px',
                                  gap: '8px',
                                  alignItems: 'center',
                                  padding: '8px 10px',
                                  borderBottom: idx < categoryPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                  background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                                }}>
                                  {isActive
                                    ? <Badge tone="success">Active</Badge>
                                    : <Badge tone="critical">Inactive</Badge>}
                                  <BlockStack gap="0">
                                    <Text as="span" fontWeight="semibold" variant="bodyMd">{it.name || '—'}</Text>
                                    <Text as="span" tone="subdued" variant="bodySm">#{it.source_id}</Text>
                                  </BlockStack>
                                  <Text as="span" variant="bodySm">{it.status ?? '—'}</Text>
                                  <Text as="span" variant="bodySm" fontWeight={it.has_seo ? 'semibold' : 'regular'}>{it.has_seo ? 'Yes' : 'No'}</Text>
                                  <Text as="span" variant="bodySm" fontWeight={it.has_description ? 'semibold' : 'regular'}>{it.has_description ? 'Yes' : 'No'}</Text>
                                  <Text as="span" variant="bodySm" fontWeight={it.has_image ? 'semibold' : 'regular'}>{it.has_image ? 'Yes' : 'No'}</Text>
                                </div>
                              )
                            })}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No categories found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  {categoryRun ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="200">
                        <Text as="h3" variant="headingSm">
                          Status
                        </Text>
                        <Text as="p">Run: #{categoryRun.id}</Text>
                        <Text as="p">State: {categoryRun.status}</Text>
                        {categoryDurationLabel ? (
                          <Text as="p">
                            {isCategoryRunning ? 'Elapsed: ' : 'Total time: '}
                            {categoryDurationLabel}
                          </Text>
                        ) : null}
                        <Text as="p">Processed: {categoryRun.processed ?? 0}</Text>
                        <Text as="p">Succeeded: {categoryRun.succeeded ?? 0}</Text>
                        <Text as="p">Failed: {categoryRun.failed ?? 0}</Text>
                        <Text as="p">Skipped: {categorySkippedCount}</Text>

                        {categoryRecentFailedItems.length > 0 ? (
                          <Box paddingBlockStart="200">
                            <Text as="h4" variant="headingSm">
                              Recent failures
                            </Text>
                            <List type="bullet">
                              {categoryRecentFailedItems.map((it) => (
                                <List.Item key={it.id}>
                                  <Text as="span" fontWeight="semibold">
                                    {it.source_id}
                                  </Text>
                                  <Text as="span">
                                    {' '}
                                    — {it.error_message || 'Failed'}
                                  </Text>
                                </List.Item>
                              ))}
                            </List>
                          </Box>
                        ) : null}
                      </BlockStack>
                    </Card>
                  ) : null}
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      7) Migrate customers
                    </Text>
                    <InlineStack gap="200">
                      {customerRun?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(customerRun)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewCustomerMigration.isPending}
                      disabled={!connected || !workerOnline || isCustomerRunning}
                      onClick={() => {
                        setCustomerPreview(null)
                        setExpandedCustomerPreviewId(null)
                        previewCustomerMigration.mutate({ limit: 10, page: 1, include_payload: true })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    <Tooltip content="Migrates all customers from PrestaShop (no date filter).">
                      <Button
                        variant="primary"
                        disabled={!canStartCustomers}
                        loading={startCustomerMigration.isPending || isCustomerRunning}
                        onClick={() => setConfirmCustomerStartOpen(true)}
                      >
                        Start customer migration
                      </Button>
                    </Tooltip>

                    <Tooltip content="Migrate customers created within a selected date filter (after, before, or between dates).">
                      <Button
                        variant="secondary"
                        disabled={!canStartCustomerFiltered}
                        loading={startFilteredCustomerMigration.isPending || isCustomerRunning}
                        onClick={() => {
                          setCustomerFilteredPreview(null)
                          setCustomerFilteredModalOpen(true)
                        }}
                        style={{
                          background: 'var(--p-color-bg-surface-info)',
                          borderColor: 'var(--p-color-border-info)',
                          color: 'var(--p-color-text)',
                        }}
                      >
                        Migrate By Date
                      </Button>
                    </Tooltip>
                    <Button
                      variant="secondary"
                      disabled={!isCustomerRunning}
                      loading={cancelCustomerMigration.isPending}
                      onClick={() => cancelCustomerMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  <Modal
                    open={customerFilteredModalOpen}
                    onClose={() => setCustomerFilteredModalOpen(false)}
                    title="Migrate customers by created date"
                    primaryAction={{
                      content: 'Preview filtered customers',
                      onAction: () => {
                        setCustomerFilteredPreview(null)
                        previewFilteredCustomerMigration.mutate({
                          mode: customerDateMode,
                          after: customerAfterDate || null,
                          before: customerBeforeDate || null,
                          limit: 10,
                          page: 1,
                          include_payload: false,
                        })
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Close',
                        onAction: () => setCustomerFilteredModalOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <BlockStack gap="300">
                        <Select
                          label="Filter mode"
                          options={[
                            { label: 'After a date', value: 'after' },
                            { label: 'Between two dates', value: 'between' },
                          ]}
                          value={customerDateMode}
                          onChange={(v) => setCustomerDateMode(v)}
                        />

                        {(customerDateMode === 'after' || customerDateMode === 'between') ? (
                          <Box
                            onClick={() => customerAfterInputRef.current?.showPicker?.()}
                            onFocusCapture={() => customerAfterInputRef.current?.showPicker?.()}
                          >
                            <TextField
                              label="After (YYYY-MM-DD)"
                              type="date"
                              value={customerAfterDate}
                              onChange={(v) => setCustomerAfterDate(v)}
                              inputRef={customerAfterInputRef}
                              autoComplete="off"
                            />
                          </Box>
                        ) : null}

                        {customerDateMode === 'between' ? (
                          <Box
                            onClick={() => customerBeforeInputRef.current?.showPicker?.()}
                            onFocusCapture={() => customerBeforeInputRef.current?.showPicker?.()}
                          >
                            <TextField
                              label="Before (YYYY-MM-DD)"
                              type="date"
                              value={customerBeforeDate}
                              onChange={(v) => setCustomerBeforeDate(v)}
                              inputRef={customerBeforeInputRef}
                              autoComplete="off"
                            />
                          </Box>
                        ) : null}

                        {previewFilteredCustomerMigration.isPending ? (
                          <InlineStack gap="200" align="start" blockAlign="center">
                            <Spinner size="small" />
                            <Text as="span">Fetching total…</Text>
                          </InlineStack>
                        ) : null}

                        {customerFilteredPreviewTotal != null ? (
                          <Banner status="info" title="Filtered total">
                            <p>Total customers matching filter (PrestaShop): {customerFilteredPreviewTotal}</p>
                          </Banner>
                        ) : null}

                        <Button
                          variant="primary"
                          disabled={customerFilteredPreviewTotal == null || customerFilteredPreviewTotal <= 0}
                          onClick={() => setConfirmCustomerFilteredStartOpen(true)}
                        >
                          Continue to start filtered migration
                        </Button>
                      </BlockStack>
                    </Modal.Section>
                  </Modal>

                  <Modal
                    open={confirmCustomerFilteredStartOpen}
                    onClose={() => setConfirmCustomerFilteredStartOpen(false)}
                    title="Start filtered customer migration?"
                    primaryAction={{
                      content: 'Start filtered migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmCustomerFilteredStartOpen(false)
                        setCustomerFilteredModalOpen(false)
                        startFilteredCustomerMigration.mutate({
                          mode: customerDateMode,
                          after: customerAfterDate || null,
                          before: customerBeforeDate || null,
                        })
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Cancel',
                        onAction: () => setConfirmCustomerFilteredStartOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <Text as="p">
                        This will migrate customers that match your date filter.
                      </Text>
                      {customerFilteredPreviewTotal != null ? (
                        <Box paddingBlockStart="200">
                          <Text as="p" tone="subdued">
                            Matching customers (PrestaShop): {customerFilteredPreviewTotal}
                          </Text>
                        </Box>
                      ) : null}
                    </Modal.Section>
                  </Modal>

                  {isCustomerFinishedSuccess ? (
                    <Banner status="success" title="Customer migration completed">
                      <p>
                        Migrated {customerRun.succeeded} customers successfully. You can now review them in Shopify Admin.
                      </p>
                    </Banner>
                  ) : null}

                  {isCustomerFinishedNoChanges ? (
                    <Banner status="info" title="No changes detected">
                      <p>
                        This run checked {customerSkippedCount} customers and skipped them because the mapped data is unchanged.
                      </p>
                    </Banner>
                  ) : null}

                  {customerPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total customers in PrestaShop: <Text as="span" fontWeight="semibold">{customerPreview.total ?? '-'}</Text>{customerPreview.page != null ? <> · Page <Text as="span" fontWeight="semibold">{customerPreview.page}</Text></> : null}</Text>

                        {customerPreviewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: '1.4fr 1fr 100px 110px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Customer Info</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Group</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Addresses</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Details</Text>
                            </div>
                            {customerPreviewItems.map((it, idx) => {
                              const expanded = expandedCustomerPreviewId === it.source_id
                              const hasPayload = !!(it.payload || it.prestashop_raw || it.prestashop_metafields)
                              const fullName = [it.first_name, it.last_name].filter(Boolean).join(' ') || '—'
                              return (
                                <div key={it.source_id} style={{
                                  borderBottom: idx < customerPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                  background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                                }}>
                                  <div style={{
                                    display: 'grid',
                                    gridTemplateColumns: '1.4fr 1fr 100px 110px',
                                    gap: '8px',
                                    alignItems: 'center',
                                    padding: '8px 10px',
                                  }}>
                                    <BlockStack gap="0">
                                      <Text as="span" fontWeight="semibold" variant="bodyMd">{fullName}</Text>
                                      <Text as="span" tone="subdued" variant="bodySm">#{it.source_id} · {it.email || '—'}</Text>
                                    </BlockStack>
                                    <Text as="span" variant="bodySm">
                                      {it.prestashop_metafields?.find(m => m.key === 'group_name')?.value || '—'}
                                    </Text>
                                    <Text as="span" variant="bodySm">{it.addresses_count ?? 0}</Text>
                                    {hasPayload ? (
                                      <Button
                                        size="micro"
                                        onClick={() => setExpandedCustomerPreviewId((prev) => (prev === it.source_id ? null : it.source_id))}
                                      >
                                        {expanded ? 'Hide' : 'Show'}
                                      </Button>
                                    ) : (
                                      <Text as="span" tone="subdued" variant="bodySm">—</Text>
                                    )}
                                  </div>
                                  {expanded && hasPayload ? (
                                    <Box padding="400" background="bg-surface-secondary" borderBlockEndWidth="025" borderColor="border-subdued">
                                      <BlockStack gap="400">
                                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: '16px' }}>
                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Customer Details</Text>
                                            <Text as="span" variant="bodySm">Name: {fullName}</Text>
                                            <Text as="span" variant="bodySm">Email: {it.email || '—'}</Text>
                                            {it.payload?.phone ? <Text as="span" variant="bodySm">Phone: {it.payload.phone}</Text> : null}
                                          </BlockStack>

                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Metadata</Text>
                                            {it.prestashop_metafields?.find(m => m.key === 'customer_number')?.value ? (
                                              <Text as="span" variant="bodySm">Customer #: {it.prestashop_metafields.find(m => m.key === 'customer_number').value}</Text>
                                            ) : null}
                                            {it.prestashop_metafields?.find(m => m.key === 'birthday')?.value ? (
                                              <Text as="span" variant="bodySm">Birthday: {it.prestashop_metafields.find(m => m.key === 'birthday').value}</Text>
                                            ) : null}
                                            {it.prestashop_metafields?.find(m => m.key === 'group_name')?.value ? (
                                              <Text as="span" variant="bodySm">Group: {it.prestashop_metafields.find(m => m.key === 'group_name').value}</Text>
                                            ) : null}
                                          </BlockStack>

                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Settings</Text>
                                            <InlineStack gap="100">
                                              <Badge tone={it.prestashop_metafields?.find(m => m.key === 'active')?.value === 'true' ? 'success' : 'critical'}>
                                                {it.prestashop_metafields?.find(m => m.key === 'active')?.value === 'true' ? 'Active' : 'Inactive'}
                                              </Badge>
                                              {it.prestashop_metafields?.find(m => m.key === 'guest')?.value === 'true' ? (
                                                <Badge tone="attention">Guest</Badge>
                                              ) : (
                                                <Badge tone="info">Registered</Badge>
                                              )}
                                            </InlineStack>
                                          </BlockStack>
                                        </div>

                                        {it.payload?.tags || it.payload?.note ? (
                                          <div style={{ display: 'grid', gridTemplateColumns: '1fr', gap: '12px', background: 'var(--p-color-bg-surface-tertiary)', padding: '12px', borderRadius: '6px' }}>
                                            {it.payload?.tags ? (
                                              <BlockStack gap="050">
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Tags</Text>
                                                <InlineStack gap="100">
                                                  {it.payload.tags.split(',').map((tag, tIdx) => (
                                                    <Badge key={tIdx}>{tag.trim()}</Badge>
                                                  ))}
                                                </InlineStack>
                                              </BlockStack>
                                            ) : null}
                                            {it.payload?.note ? (
                                              <BlockStack gap="050">
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Notes</Text>
                                                <Text as="p" variant="bodySm" style={{ whiteSpace: 'pre-wrap' }}>{it.payload.note}</Text>
                                              </BlockStack>
                                            ) : null}
                                          </div>
                                        ) : null}

                                        {it.payload?.addresses && it.payload.addresses.length > 0 ? (
                                          <BlockStack gap="200">
                                            <Text as="h4" variant="headingSm">Mapped Addresses ({it.payload.addresses.length})</Text>
                                            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(220px, 1fr))', gap: '12px' }}>
                                              {it.payload.addresses.map((addr, aIdx) => {
                                                return (
                                                  <div key={aIdx} style={{ border: '1px solid var(--p-color-border-subdued)', padding: '10px', borderRadius: '6px', background: 'var(--p-color-bg-surface-primary)' }}>
                                                    <BlockStack gap="050">
                                                      <Text as="p" fontWeight="bold" variant="bodySm">
                                                        {[addr.firstName, addr.lastName].filter(Boolean).join(' ') || 'Address'} {aIdx === 0 ? <Text as="span" tone="subdued" fontWeight="normal"> (Default)</Text> : null}
                                                      </Text>
                                                      {addr.company ? <Text as="p" variant="bodySm" tone="subdued">{addr.company}</Text> : null}
                                                      <Text as="p" variant="bodySm">{addr.address1}</Text>
                                                      {addr.address2 ? <Text as="p" variant="bodySm">{addr.address2}</Text> : null}
                                                      <Text as="p" variant="bodySm">{addr.zip} {addr.city}</Text>
                                                      <Text as="p" variant="bodySm" tone="subdued">{[addr.province, addr.countryCode].filter(Boolean).join(', ')}</Text>
                                                      {addr.phone ? <Text as="p" variant="bodySm" tone="subdued">Phone: {addr.phone}</Text> : null}
                                                    </BlockStack>
                                                  </div>
                                                )
                                              })}
                                            </div>
                                          </BlockStack>
                                        ) : null}


                                      </BlockStack>
                                    </Box>
                                  ) : null}
                                </div>
                              )
                            })}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No customers found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  <Modal
                    open={confirmCustomerStartOpen}
                    onClose={() => setConfirmCustomerStartOpen(false)}
                    title="Ready to start customer migration?"
                    primaryAction={{
                      content: 'Start customer migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmCustomerStartOpen(false)
                        startCustomerMigration.mutate()
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Cancel',
                        onAction: () => setConfirmCustomerStartOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <Text as="p">We’ll start syncing your PrestaShop customers into Shopify.</Text>
                      <Box paddingBlockStart="200">
                        <Text as="p" tone="subdued">
                          Before you continue, we recommend running <Text as="span" fontWeight="semibold">Preview (dry run)</Text>.
                        </Text>
                      </Box>
                    </Modal.Section>
                  </Modal>

                  <Card background="bg-surface-secondary">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">
                        Status
                      </Text>
                      <Text as="p">Run: {customerRun ? `#${customerRun.id}` : '-'}</Text>
                      <Text as="p">State: {customerRun ? customerRun.status : '-'}</Text>
                      {customerDurationLabel ? (
                        <Text as="p">
                          {isCustomerRunning ? 'Elapsed: ' : 'Total time: '}
                          {customerDurationLabel}
                        </Text>
                      ) : null}
                      <Text as="p">Processed: {customerRun ? customerRun.processed : 0}</Text>
                      <Text as="p">Succeeded: {customerRun ? customerRun.succeeded : 0}</Text>
                      <Text as="p">Failed: {customerRun ? customerRun.failed : 0}</Text>
                      {customerRun ? <Text as="p">Skipped: {customerSkippedCount}</Text> : null}

                      {recentCustomerFailedItems.length > 0 ? (
                        <Box paddingBlockStart="200">
                          <Text as="h4" variant="headingSm">
                            Recent failures
                          </Text>
                          <List type="bullet">
                            {recentCustomerFailedItems.map((it) => (
                              <List.Item key={it.id}>
                                <Text as="span" fontWeight="semibold">
                                  {it.source_id}
                                </Text>
                                <Text as="span">
                                  {' '}
                                  —
                                  {(() => {
                                    const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                                    const shopifyErrMsg = ctx?.errors?.[0]?.message || ctx?.errors?.[0]?.error || null
                                    const userErrMsg = ctx?.userErrors?.[0]?.message || null
                                    return shopifyErrMsg || userErrMsg || it.error_message || 'Failed'
                                  })()}
                                </Text>
                              </List.Item>
                            ))}
                          </List>
                        </Box>
                      ) : null}
                    </BlockStack>
                  </Card>
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      8) Migrate orders
                    </Text>
                    <InlineStack gap="200">
                      {orderRun?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(orderRun)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewOrderMigration.isPending}
                      disabled={!connected || !workerOnline || isOrderRunning}
                      onClick={() => {
                        setOrderPreview(null)
                        setExpandedOrderPreviewId(null)
                        previewOrderMigration.mutate({ limit: 10, page: 1, include_payload: true })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    <Tooltip content="Start a full order migration (all orders).">
                      <Button
                        variant="primary"
                        disabled={!canStartOrders}
                        loading={startOrderMigration.isPending || isOrderRunning}
                        onClick={() => setConfirmOrderStartOpen(true)}
                      >
                        Start order migration
                      </Button>
                    </Tooltip>

                    <Tooltip content="Migrate orders after a date or within a date range.">
                      <Button
                        variant="secondary"
                        disabled={!canStartOrderFiltered}
                        loading={startFilteredOrderMigration.isPending || isOrderRunning}
                        onClick={() => {
                          setOrderFilteredPreview(null)
                          setOrderFilteredModalOpen(true)
                        }}
                        style={{
                          background: 'var(--p-color-bg-surface-info)',
                          borderColor: 'var(--p-color-border-info)',
                          color: 'var(--p-color-text)',
                        }}
                      >
                        Migrate By Date
                      </Button>
                    </Tooltip>
                    <Button
                      variant="secondary"
                      disabled={!isOrderRunning}
                      loading={cancelOrderMigration.isPending}
                      onClick={() => cancelOrderMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  {connected && workerOnline && !orderPrerequisitesReady && !isOrderRunning ? (
                    <Banner status="warning" title="Order migration prerequisites required">
                      {orderPrerequisiteMessages.length > 0 ? (
                        <List type="bullet">
                          {orderPrerequisiteMessages.map((message) => (
                            <List.Item key={message}>{message}</List.Item>
                          ))}
                        </List>
                      ) : (
                        <p>Complete product and customer migration before migrating orders.</p>
                      )}
                    </Banner>
                  ) : null}

                  <Modal
                    open={orderFilteredModalOpen}
                    onClose={() => setOrderFilteredModalOpen(false)}
                    title="Migrate orders by order date"
                    primaryAction={{
                      content: 'Preview filtered orders',
                      onAction: () => {
                        setOrderFilteredPreview(null)
                        previewFilteredOrderMigration.mutate({
                          mode: orderDateMode,
                          after: orderAfterDate || null,
                          before: orderBeforeDate || null,
                          limit: 10,
                          page: 1,
                          include_payload: false,
                        })
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Close',
                        onAction: () => setOrderFilteredModalOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <BlockStack gap="300">
                        <Select
                          label="Filter mode"
                          options={[
                            { label: 'After a date', value: 'after' },
                            { label: 'Between two dates', value: 'between' },
                          ]}
                          value={orderDateMode}
                          onChange={(v) => setOrderDateMode(v)}
                        />

                        {(orderDateMode === 'after' || orderDateMode === 'between') ? (
                          <Box onClick={() => orderAfterInputRef.current?.showPicker?.()} onFocusCapture={() => orderAfterInputRef.current?.showPicker?.()}>
                            <TextField
                              label="After (YYYY-MM-DD)"
                              type="date"
                              value={orderAfterDate}
                              onChange={(v) => setOrderAfterDate(v)}
                              inputRef={orderAfterInputRef}
                              autoComplete="off"
                            />
                          </Box>
                        ) : null}

                        {orderDateMode === 'between' ? (
                          <Box onClick={() => orderBeforeInputRef.current?.showPicker?.()} onFocusCapture={() => orderBeforeInputRef.current?.showPicker?.()}>
                            <TextField
                              label="Before (YYYY-MM-DD)"
                              type="date"
                              value={orderBeforeDate}
                              onChange={(v) => setOrderBeforeDate(v)}
                              inputRef={orderBeforeInputRef}
                              autoComplete="off"
                            />
                          </Box>
                        ) : null}

                        {previewFilteredOrderMigration.isPending ? (
                          <InlineStack gap="200" align="start" blockAlign="center">
                            <Spinner size="small" />
                            <Text as="span">Fetching total…</Text>
                          </InlineStack>
                        ) : null}

                        {orderFilteredPreviewTotal != null ? (
                          <Banner status="info" title="Filtered total">
                            <p>Total orders matching filter (PrestaShop): {orderFilteredPreviewTotal}</p>
                          </Banner>
                        ) : null}

                        <Button
                          variant="primary"
                          disabled={orderFilteredPreviewTotal == null || orderFilteredPreviewTotal <= 0}
                          onClick={() => setConfirmOrderFilteredStartOpen(true)}
                        >
                          Continue to start filtered migration
                        </Button>
                      </BlockStack>
                    </Modal.Section>
                  </Modal>

                  <Modal
                    open={confirmOrderFilteredStartOpen}
                    onClose={() => setConfirmOrderFilteredStartOpen(false)}
                    title="Start filtered order migration?"
                    primaryAction={{
                      content: 'Start filtered migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmOrderFilteredStartOpen(false)
                        setOrderFilteredModalOpen(false)
                        startFilteredOrderMigration.mutate({
                          location_gid: locationGid,
                          mode: orderDateMode,
                          after: orderAfterDate || null,
                          before: orderBeforeDate || null,
                        })
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Cancel',
                        onAction: () => setConfirmOrderFilteredStartOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <Text as="p">This will migrate orders that match your date filter.</Text>
                      {orderFilteredPreviewTotal != null ? (
                        <Box paddingBlockStart="200">
                          <Text as="p" tone="subdued">Matching orders (PrestaShop): {orderFilteredPreviewTotal}</Text>
                        </Box>
                      ) : null}
                    </Modal.Section>
                  </Modal>

                  {isOrderFinishedSuccess ? (
                    <Banner status="success" title="Order migration completed">
                      <p>
                        Migrated {orderRun.succeeded} orders successfully. You can now review them in Shopify Admin.
                      </p>
                    </Banner>
                  ) : null}

                  {isOrderFinishedNoChanges ? (
                    <Banner status="info" title="No changes detected">
                      <p>This run did not create new orders.</p>
                    </Banner>
                  ) : null}

                  {orderPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total orders in PrestaShop: <Text as="span" fontWeight="semibold">{orderPreview.total ?? '-'}</Text>{orderPreview.page != null ? <> · Page <Text as="span" fontWeight="semibold">{orderPreview.page}</Text></> : null}</Text>

                        {orderPreviewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: '1.4fr 1fr 100px 110px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Order Info</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Total</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Items</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Details</Text>
                            </div>
                            {orderPreviewItems.map((it, idx) => {
                              const expanded = expandedOrderPreviewId === it.source_id
                              const hasPayload = !!(it.payload || it.prestashop_raw || it.prestashop_metafields)
                              return (
                                <div key={it.source_id} style={{
                                  borderBottom: idx < orderPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                  background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                                }}>
                                  <div style={{
                                    display: 'grid',
                                    gridTemplateColumns: '1.4fr 1fr 100px 110px',
                                    gap: '8px',
                                    alignItems: 'center',
                                    padding: '8px 10px',
                                  }}>
                                    <BlockStack gap="0">
                                      <Text as="span" fontWeight="semibold" variant="bodyMd">{it.order_number || '—'}</Text>
                                      <Text as="span" tone="subdued" variant="bodySm">#{it.source_id} · {it.email || '—'}</Text>
                                    </BlockStack>
                                    <Text as="span" variant="bodySm">
                                      {it.amount_total ? `${it.amount_total} ${it.currency || ''}` : '—'}
                                    </Text>
                                    <Text as="span" variant="bodySm">{it.line_items_count ?? 0}</Text>
                                    {hasPayload ? (
                                      <Button
                                        size="micro"
                                        onClick={() => setExpandedOrderPreviewId((prev) => (prev === it.source_id ? null : it.source_id))}
                                      >
                                        {expanded ? 'Hide' : 'Show'}
                                      </Button>
                                    ) : (
                                      <Text as="span" tone="subdued" variant="bodySm">—</Text>
                                    )}
                                  </div>
                                  {expanded && hasPayload ? (
                                    <Box padding="400" background="bg-surface-secondary" borderBlockEndWidth="025" borderColor="border-subdued">
                                      <BlockStack gap="400">
                                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: '16px' }}>
                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Order Details</Text>
                                            <Text as="span" variant="bodySm">Reference: {it.order_number || '—'}</Text>
                                            <Text as="span" variant="bodySm">Total Paid: {it.amount_total ? `${it.amount_total} ${it.currency || ''}` : '—'}</Text>
                                            <Text as="span" variant="bodySm">Date: {it.payload?.processedAt ? new Date(it.payload.processedAt).toLocaleString() : '—'}</Text>
                                          </BlockStack>

                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Customer Info</Text>
                                            <Text as="span" variant="bodySm">Email: {it.email || '—'}</Text>
                                            {it.payload?.phone ? <Text as="span" variant="bodySm">Phone: {it.payload.phone}</Text> : null}
                                          </BlockStack>

                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Statuses</Text>
                                            <InlineStack gap="100">
                                              <Badge tone={it.payload?.financialStatus === 'PAID' ? 'success' : 'attention'}>
                                                Payment: {it.payload?.financialStatus || 'PENDING'}
                                              </Badge>
                                              {it.payload?.fulfillmentStatus ? (
                                                <Badge tone={it.payload.fulfillmentStatus === 'FULFILLED' ? 'success' : 'warning'}>
                                                  Fulfillment: {it.payload.fulfillmentStatus}
                                                </Badge>
                                              ) : (
                                                <Badge>Unfulfilled</Badge>
                                              )}
                                            </InlineStack>
                                          </BlockStack>

                                          {(() => {
                                            const invoicePdfMeta = it.prestashop_metafields?.find(m => m.key === 'invoice_pdf');
                                            const deliveryPdfMeta = it.prestashop_metafields?.find(m => m.key === 'delivery_pdf');
                                            return (
                                              <BlockStack gap="100">
                                                <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">PDF Documents</Text>
                                                <Text as="span" variant="bodySm">
                                                  Invoice PDF:{' '}
                                                  <Text as="span" fontWeight="semibold" tone={invoicePdfMeta?.value ? 'success' : 'subdued'}>
                                                    {invoicePdfMeta?.value ? 'Available' : 'Not available'}
                                                  </Text>
                                                </Text>
                                                <Text as="span" variant="bodySm">
                                                  Delivery Slip PDF:{' '}
                                                  <Text as="span" fontWeight="semibold" tone={deliveryPdfMeta?.value ? 'success' : 'subdued'}>
                                                    {deliveryPdfMeta?.value ? 'Available' : 'Not available'}
                                                  </Text>
                                                </Text>
                                              </BlockStack>
                                            );
                                          })()}
                                        </div>

                                        {it.payload?.tags || it.payload?.note ? (
                                          <div style={{ display: 'grid', gridTemplateColumns: '1fr', gap: '12px', background: 'var(--p-color-bg-surface-tertiary)', padding: '12px', borderRadius: '6px' }}>
                                            {it.payload?.tags ? (
                                              <BlockStack gap="050">
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Tags</Text>
                                                <InlineStack gap="100">
                                                  {(typeof it.payload.tags === 'string' ? it.payload.tags : '').split(',').map((tag, tIdx) => (
                                                    <Badge key={tIdx}>{tag.trim()}</Badge>
                                                  ))}
                                                </InlineStack>
                                              </BlockStack>
                                            ) : null}
                                            {it.payload?.note ? (
                                              <BlockStack gap="050">
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Notes</Text>
                                                <Text as="p" variant="bodySm" style={{ whiteSpace: 'pre-wrap' }}>{it.payload.note}</Text>
                                              </BlockStack>
                                            ) : null}
                                          </div>
                                        ) : null}

                                        {it.payload?.lineItems && it.payload.lineItems.length > 0 ? (
                                          <BlockStack gap="200">
                                            <Text as="h4" variant="headingSm">Line Items ({it.payload.lineItems.length})</Text>
                                            <div style={{ border: '1px solid var(--p-color-border-subdued)', borderRadius: '6px', overflow: 'hidden' }}>
                                              <div style={{ display: 'grid', gridTemplateColumns: '2fr 1fr 1fr 1fr', gap: '8px', padding: '6px 12px', background: 'var(--p-color-bg-surface-tertiary)', borderBottom: '1px solid var(--p-color-border-subdued)' }}>
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Product Name</Text>
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">SKU/Identifier</Text>
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Quantity</Text>
                                                <Text as="span" variant="bodySm" fontWeight="bold" tone="subdued">Total Price</Text>
                                              </div>
                                              {it.payload.lineItems.map((line, lIdx) => {
                                                const unitPrice = line.priceSet?.shopMoney?.amount || line.unitPrice || '0.00';
                                                return (
                                                  <div key={lIdx} style={{ display: 'grid', gridTemplateColumns: '2fr 1fr 1fr 1fr', gap: '8px', padding: '8px 12px', borderBottom: lIdx < it.payload.lineItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none', background: 'var(--p-color-bg-surface-primary)' }}>
                                                    <Text as="span" variant="bodySm" fontWeight="semibold">{line.title || line.label || '—'}</Text>
                                                    <Text as="span" variant="bodySm" tone="subdued">{line.sku || line.identifier || '—'}</Text>
                                                    <Text as="span" variant="bodySm">{line.quantity ?? 1}</Text>
                                                    <Text as="span" variant="bodySm">{unitPrice} {it.currency || ''}</Text>
                                                  </div>
                                                )
                                              })}
                                            </div>
                                          </BlockStack>
                                        ) : null}

                                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '16px' }}>
                                          {it.payload?.billingAddress ? (
                                            <BlockStack gap="100">
                                              <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Billing Address</Text>
                                              <div style={{ border: '1px solid var(--p-color-border-subdued)', padding: '12px', borderRadius: '6px', background: 'var(--p-color-bg-surface-primary)' }}>
                                                <BlockStack gap="050">
                                                  <Text as="p" fontWeight="bold" variant="bodySm">
                                                    {[it.payload.billingAddress.firstName, it.payload.billingAddress.lastName].filter(Boolean).join(' ') || 'Billing Address'}
                                                  </Text>
                                                  {it.payload.billingAddress.company ? <Text as="p" variant="bodySm" tone="subdued">{it.payload.billingAddress.company}</Text> : null}
                                                  <Text as="p" variant="bodySm">{it.payload.billingAddress.address1}</Text>
                                                  {it.payload.billingAddress.address2 ? <Text as="p" variant="bodySm">{it.payload.billingAddress.address2}</Text> : null}
                                                  <Text as="p" variant="bodySm">{it.payload.billingAddress.zip} {it.payload.billingAddress.city}</Text>
                                                  <Text as="p" variant="bodySm" tone="subdued">{[it.payload.billingAddress.province, it.payload.billingAddress.countryCode].filter(Boolean).join(', ')}</Text>
                                                  {it.payload.billingAddress.phone ? <Text as="p" variant="bodySm" tone="subdued">Phone: {it.payload.billingAddress.phone}</Text> : null}
                                                </BlockStack>
                                              </div>
                                            </BlockStack>
                                          ) : null}

                                          {it.payload?.shippingAddress ? (
                                            <BlockStack gap="100">
                                              <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Shipping Address</Text>
                                              <div style={{ border: '1px solid var(--p-color-border-subdued)', padding: '12px', borderRadius: '6px', background: 'var(--p-color-bg-surface-primary)' }}>
                                                <BlockStack gap="050">
                                                  <Text as="p" fontWeight="bold" variant="bodySm">
                                                    {[it.payload.shippingAddress.firstName, it.payload.shippingAddress.lastName].filter(Boolean).join(' ') || 'Shipping Address'}
                                                  </Text>
                                                  {it.payload.shippingAddress.company ? <Text as="p" variant="bodySm" tone="subdued">{it.payload.shippingAddress.company}</Text> : null}
                                                  <Text as="p" variant="bodySm">{it.payload.shippingAddress.address1}</Text>
                                                  {it.payload.shippingAddress.address2 ? <Text as="p" variant="bodySm">{it.payload.shippingAddress.address2}</Text> : null}
                                                  <Text as="p" variant="bodySm">{it.payload.shippingAddress.zip} {it.payload.shippingAddress.city}</Text>
                                                  <Text as="p" variant="bodySm" tone="subdued">{[it.payload.shippingAddress.province, it.payload.shippingAddress.countryCode].filter(Boolean).join(', ')}</Text>
                                                  {it.payload.shippingAddress.phone ? <Text as="p" variant="bodySm" tone="subdued">Phone: {it.payload.shippingAddress.phone}</Text> : null}
                                                </BlockStack>
                                              </div>
                                            </BlockStack>
                                          ) : null}
                                        </div>


                                      </BlockStack>
                                    </Box>
                                  ) : null}
                                </div>
                              )
                            })}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No orders found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  <Modal
                    open={confirmOrderStartOpen}
                    onClose={() => setConfirmOrderStartOpen(false)}
                    title="Ready to start order migration?"
                    primaryAction={{
                      content: 'Start order migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmOrderStartOpen(false)
                        startOrderMigration.mutate()
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Cancel',
                        onAction: () => setConfirmOrderStartOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <Text as="p">We’ll start creating orders in Shopify based on your PrestaShop order history.</Text>
                      <Box paddingBlockStart="200">
                        <Text as="p" tone="subdued">
                          Before you continue, we recommend running <Text as="span" fontWeight="semibold">Preview (dry run)</Text> and validating the mapped
                          totals, addresses, and line items.
                        </Text>
                      </Box>
                    </Modal.Section>
                  </Modal>

                  <Card background="bg-surface-secondary">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">
                        Status
                      </Text>
                      <Text as="p">Run: {orderRun ? `#${orderRun.id}` : '-'}</Text>
                      <Text as="p">State: {orderRun ? orderRun.status : '-'}</Text>
                      {orderDurationLabel ? (
                        <Text as="p">
                          {isOrderRunning ? 'Elapsed: ' : 'Total time: '}
                          {orderDurationLabel}
                        </Text>
                      ) : null}
                      <Text as="p">Processed: {orderRun ? orderRun.processed : 0}</Text>
                      <Text as="p">Succeeded: {orderRun ? orderRun.succeeded : 0}</Text>
                      <Text as="p">Failed: {orderRun ? orderRun.failed : 0}</Text>
                      {orderRun ? <Text as="p">Skipped: {orderSkippedCount}</Text> : null}

                      {recentOrderFailedItems.length > 0 ? (
                        <Box paddingBlockStart="200">
                          <Text as="h4" variant="headingSm">
                            Recent failures
                          </Text>
                          <List type="bullet">
                            {recentOrderFailedItems.map((it) => (
                              <List.Item key={it.id}>
                                <Text as="span" fontWeight="semibold">
                                  {it.source_id}
                                </Text>
                                <Text as="span">
                                  {' '}
                                  —
                                  {(() => {
                                    const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                                    const shopifyErrMsg = ctx?.errors?.[0]?.message || ctx?.errors?.[0]?.error || null
                                    const userErrMsg = ctx?.userErrors?.[0]?.message || null
                                    return shopifyErrMsg || userErrMsg || it.error_message || 'Failed'
                                  })()}
                                </Text>
                              </List.Item>
                            ))}
                          </List>
                        </Box>
                      ) : null}
                    </BlockStack>
                  </Card>
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      9) Migrate newsletter recipients
                    </Text>
                    <InlineStack gap="200">
                      {newsletterRun?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(newsletterRun)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>

                  {connected && workerOnline && !newsletterPrerequisitesReady && !isNewsletterRunning ? (
                    <Banner status="warning" title="Newsletter migration prerequisites required">
                      {newsletterPrerequisiteMessages.length > 0 ? (
                        <List type="bullet">
                          {newsletterPrerequisiteMessages.map((message) => (
                            <List.Item key={message}>{message}</List.Item>
                          ))}
                        </List>
                      ) : (
                        <p>Complete customer migration before migrating newsletter recipients.</p>
                      )}
                    </Banner>
                  ) : null}

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewNewsletterMigration.isPending}
                      disabled={!connected || !workerOnline || isNewsletterRunning}
                      onClick={() => {
                        setNewsletterPreview(null)
                        setExpandedNewsletterPreviewId(null)
                        previewNewsletterMigration.mutate({ limit: 10, page: 1, include_payload: true })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    <Button
                      variant="primary"
                      disabled={!canStartNewsletter}
                      loading={startNewsletterMigration.isPending || isNewsletterRunning}
                      onClick={() => setConfirmNewsletterStartOpen(true)}
                    >
                      Start newsletter migration
                    </Button>
                    <Button
                      variant="secondary"
                      disabled={!isNewsletterRunning}
                      loading={cancelNewsletterMigration.isPending}
                      onClick={() => cancelNewsletterMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  {newsletterPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total recipients in PrestaShop: <Text as="span" fontWeight="semibold">{newsletterPreview.total ?? '-'}</Text>{newsletterPreview.page != null ? <> · Page <Text as="span" fontWeight="semibold">{newsletterPreview.page}</Text></> : null}</Text>

                        {newsletterPreviewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: '80px 1.4fr 1.2fr 110px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Email</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Name</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Details</Text>
                            </div>
                            {newsletterPreviewItems.map((it, idx) => {
                              const key = it.source_id || it.email
                              const expanded = expandedNewsletterPreviewId === key
                              const hasPayload = !!(it.payload || it.prestashop_raw)
                              return (
                                <div key={key} style={{
                                  borderBottom: idx < newsletterPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                  background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                                }}>
                                  <div style={{
                                    display: 'grid',
                                    gridTemplateColumns: '80px 1.4fr 1.2fr 110px',
                                    gap: '8px',
                                    alignItems: 'center',
                                    padding: '8px 10px',
                                  }}>
                                    {it.active
                                      ? <Badge tone="success">Active</Badge>
                                      : <Badge tone="critical">Inactive</Badge>}
                                    <Text as="span" variant="bodyMd" fontWeight="semibold">{it.email || '—'}</Text>
                                    <Text as="span" variant="bodySm">{it.name || '—'}</Text>
                                    {hasPayload ? (
                                      <Button
                                        size="micro"
                                        onClick={() => setExpandedNewsletterPreviewId((prev) => (prev === key ? null : key))}
                                      >
                                        {expanded ? 'Hide' : 'Show'}
                                      </Button>
                                    ) : (
                                      <Text as="span" tone="subdued" variant="bodySm">—</Text>
                                    )}
                                  </div>
                                  {expanded && hasPayload ? (
                                    <Box padding="400" background="bg-surface-secondary" borderBlockEndWidth="025" borderColor="border-subdued">
                                      <BlockStack gap="400">
                                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: '16px' }}>
                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Shopify Mapped Payload</Text>
                                            <Text as="span" variant="bodySm">First Name: {it.payload?.firstName || '—'}</Text>
                                            <Text as="span" variant="bodySm">Last Name: {it.payload?.lastName || '—'}</Text>
                                            <Text as="span" variant="bodySm">Marketing Consent: {it.payload?.emailMarketingConsent?.marketingState || '—'}</Text>
                                            <Text as="span" variant="bodySm">Tags: {it.payload?.tags || '—'}</Text>
                                          </BlockStack>
                                          <BlockStack gap="100">
                                            <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Raw PrestaShop Info</Text>
                                            <Text as="span" variant="bodySm">Customer ID: #{it.prestashop_raw?.id || '—'}</Text>
                                            <Text as="span" variant="bodySm">Active: {it.prestashop_raw?.active ? 'Yes' : 'No'}</Text>
                                            <Text as="span" variant="bodySm">Newsletter: {it.prestashop_raw?.newsletter ? 'Yes' : 'No'}</Text>
                                          </BlockStack>
                                        </div>
                                        <BlockStack gap="100">
                                          <Text as="span" variant="bodySm" tone="subdued" fontWeight="bold">Shopify API JSON Payload</Text>
                                          <pre style={{
                                            margin: 0,
                                            padding: '10px',
                                            background: 'var(--p-color-bg-surface-tertiary)',
                                            borderRadius: '6px',
                                            overflow: 'auto',
                                            fontSize: '12px',
                                            maxHeight: '200px'
                                          }}>
                                            {JSON.stringify(it.payload, null, 2)}
                                          </pre>
                                        </BlockStack>
                                      </BlockStack>
                                    </Box>
                                  ) : null}
                                </div>
                              )
                            })}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No newsletter recipients found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  <Modal
                    open={confirmNewsletterStartOpen}
                    onClose={() => setConfirmNewsletterStartOpen(false)}
                    title="Ready to start newsletter migration?"
                    primaryAction={{
                      content: 'Start newsletter migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmNewsletterStartOpen(false)
                        startNewsletterMigration.mutate()
                      },
                    }}
                    secondaryActions={[
                      {
                        content: 'Cancel',
                        onAction: () => setConfirmNewsletterStartOpen(false),
                      },
                    ]}
                  >
                    <Modal.Section>
                      <Text as="p">
                        We’ll sync PrestaShop newsletter recipients into Shopify Customers and set Email subscription based on their active status.
                      </Text>
                    </Modal.Section>
                  </Modal>

                  <Card background="bg-surface-secondary">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">
                        Status
                      </Text>
                      <Text as="p">Run: {newsletterRun ? `#${newsletterRun.id}` : '-'}</Text>
                      <Text as="p">State: {newsletterRun ? newsletterRun.status : '-'}</Text>
                      {newsletterDurationLabel ? <Text as="p">Total time: {newsletterDurationLabel}</Text> : null}
                      <Text as="p">Processed: {newsletterRun ? newsletterRun.processed : 0}</Text>
                      <Text as="p">Succeeded: {newsletterRun ? newsletterRun.succeeded : 0}</Text>
                      <Text as="p">Failed: {newsletterRun ? newsletterRun.failed : 0}</Text>
                      {newsletterRun ? (
                        <Text as="p">
                          Skipped:{' '}
                          {Math.max(
                            0,
                            Number(newsletterRun.processed || 0) - Number(newsletterRun.succeeded || 0) - Number(newsletterRun.failed || 0)
                          )}
                        </Text>
                      ) : null}

                      {recentNewsletterFailedItems.length > 0 ? (
                        <Box paddingBlockStart="200">
                          <Text as="h4" variant="headingSm">
                            Recent failures
                          </Text>
                          <List type="bullet">
                            {recentNewsletterFailedItems.map((it) => (
                              <List.Item key={it.id}>
                                <Text as="span" fontWeight="semibold">
                                  {it.source_id}
                                </Text>
                                <Text as="span">
                                  {' '}
                                  —
                                  {(() => {
                                    const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                                    const shopifyErrMsg = ctx?.errors?.[0]?.message || ctx?.errors?.[0]?.error || null
                                    const userErrMsg = ctx?.userErrors?.[0]?.message || null
                                    return shopifyErrMsg || userErrMsg || it.error_message || 'Failed'
                                  })()}
                                </Text>
                              </List.Item>
                            ))}
                          </List>
                        </Box>
                      ) : null}
                    </BlockStack>
                  </Card>
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      10) Migrate URL redirects (301)
                    </Text>
                    <InlineStack gap="200">
                      <Button
                        icon={ImportIcon}
                        variant="tertiary"
                        onClick={async () => {
                          try {
                            const { blob, filename } = await api.downloadBlob('/api/migration/url-redirects/download-csv?products_enabled=' + (redirectProductsEnabled ? '1' : '0') + '&categories_enabled=' + (redirectCategoriesEnabled ? '1' : '0'), { method: 'GET' })
                            const url = window.URL.createObjectURL(blob)
                            const a = document.createElement('a')
                            a.href = url
                            a.download = filename || 'url-redirect-mappings.csv'
                            document.body.appendChild(a)
                            a.click()
                            a.remove()
                            window.URL.revokeObjectURL(url)
                          } catch (e) {
                            setToast({ content: e?.message || 'Failed to download CSV', error: true })
                          }
                        }}
                      >
                        Download CSV
                      </Button>
                    </InlineStack>
                  </InlineStack>

                  <Text as="p" tone="subdued">
                    Generate 301 redirects from old PrestaShop URLs to new Shopify URLs for products and categories.
                    Old URL paths use the format {'/{id}-{link_rewrite}'}. New URLs point to {'/products/{handle}'} or {'/collections/{handle}'}.
                  </Text>

                  <BlockStack gap="200">
                    <Checkbox
                      label="Generate redirects for products"
                      checked={redirectProductsEnabled}
                      onChange={setRedirectProductsEnabled}
                      disabled={isUrlRedirectRunning}
                    />
                    <Checkbox
                      label="Generate redirects for categories"
                      checked={redirectCategoriesEnabled}
                      onChange={setRedirectCategoriesEnabled}
                      disabled={isUrlRedirectRunning}
                    />
                  </BlockStack>

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewUrlRedirectMigration.isPending}
                      disabled={!connected || !workerOnline || isUrlRedirectRunning || (!redirectProductsEnabled && !redirectCategoriesEnabled)}
                      onClick={() => {
                        setUrlRedirectPreview(null)
                        previewUrlRedirectMigration.mutate({
                          limit: 5,
                          products_enabled: redirectProductsEnabled,
                          categories_enabled: redirectCategoriesEnabled,
                        })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    <Button
                      variant="primary"
                      disabled={!canStartUrlRedirect || (!redirectProductsEnabled && !redirectCategoriesEnabled)}
                      loading={startUrlRedirectMigration.isPending || isUrlRedirectRunning}
                      onClick={() => startUrlRedirectMigration.mutate({
                        products_enabled: redirectProductsEnabled,
                        categories_enabled: redirectCategoriesEnabled,
                      })}
                    >
                      {isUrlRedirectRunning ? 'Running\u2026' : 'Start URL redirect migration'}
                    </Button>
                    <Button
                      variant="secondary"
                      disabled={!isUrlRedirectRunning}
                      loading={cancelUrlRedirectMigration.isPending}
                      onClick={() => cancelUrlRedirectMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  {urlRedirectPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total redirects: <Text as="span" fontWeight="semibold">{urlRedirectPreview.total ?? '-'}</Text></Text>

                        {urlRedirectPreviewItems.length > 0 ? (
                          <>
                            <div style={{ display: 'grid', gridTemplateColumns: '110px 1fr 1fr 1fr', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Type</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Name</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Old URL</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">New URL</Text>
                            </div>
                            {urlRedirectPreviewItems.map((it, idx) => (
                              <div key={it.source_type + '_' + it.source_id + '_' + idx} style={{
                                display: 'grid',
                                gridTemplateColumns: '110px 1fr 1fr 1fr',
                                gap: '8px',
                                alignItems: 'center',
                                padding: '8px 10px',
                                borderBottom: idx < urlRedirectPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                              }}>
                                <Badge tone={it.source_type === 'product' ? 'info' : 'attention'}>{it.source_type}</Badge>
                                <BlockStack gap="0">
                                  <Text as="span" fontWeight="semibold" variant="bodyMd">{it.name || '—'}</Text>
                                  <Text as="span" tone="subdued" variant="bodySm">#{it.source_id}</Text>
                                </BlockStack>
                                <Text as="span" variant="bodySm" breakWord>{it.old_url}</Text>
                                <Text as="span" variant="bodySm" breakWord>{it.new_url}</Text>
                              </div>
                            ))}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No redirects found.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  {urlRedirectRun?.status === 'finished' ? (
                    <Banner tone="success" title="URL redirect migration completed">
                      <Text as="p">
                        Processed {urlRedirectRun.processed} items ({urlRedirectRun.succeeded} succeeded, {urlRedirectRun.failed} failed).
                      </Text>
                    </Banner>
                  ) : null}

                  <Card background="bg-surface-secondary">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">
                        Status
                      </Text>
                      <Text as="p">Run: {urlRedirectRun ? `#${urlRedirectRun.id}` : '-'}</Text>
                      <Text as="p">State: {urlRedirectRun ? urlRedirectRun.status : '-'}</Text>
                      {urlRedirectDurationLabel ? <Text as="p">Total time: {urlRedirectDurationLabel}</Text> : null}
                      <Text as="p">Processed: {urlRedirectRun ? urlRedirectRun.processed : 0}</Text>
                      <Text as="p">Succeeded: {urlRedirectRun ? urlRedirectRun.succeeded : 0}</Text>
                      <Text as="p">Failed: {urlRedirectRun ? urlRedirectRun.failed : 0}</Text>

                      {urlRedirectMappingCounts ? (
                        <>
                          <Divider />
                          <Text as="h4" variant="headingSm">Mapping totals</Text>
                          <Text as="p">Total mappings: {urlRedirectMappingCounts.total}</Text>
                          <Text as="p">Created: {urlRedirectMappingCounts.created}</Text>
                          <Text as="p">Pending: {urlRedirectMappingCounts.pending}</Text>
                          <Text as="p">Failed: {urlRedirectMappingCounts.failed}</Text>
                        </>
                      ) : null}

                      {recentUrlRedirectFailedItems.length > 0 ? (
                        <Box paddingBlockStart="200">
                          <Text as="h4" variant="headingSm">
                            Recent failures
                          </Text>
                          <List type="bullet">
                            {recentUrlRedirectFailedItems.map((it) => (
                              <List.Item key={it.id}>
                                <Text as="span" fontWeight="semibold">
                                  {it.source_id}
                                </Text>
                                <Text as="span">
                                  {' '}
                                  —
                                  {(() => {
                                    const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                                    const shopifyErrMsg = ctx?.errors?.[0]?.message || ctx?.errors?.[0]?.error || null
                                    const userErrMsg = ctx?.userErrors?.[0]?.message || null
                                    return shopifyErrMsg || userErrMsg || it.error_message || 'Failed'
                                  })()}
                                </Text>
                              </List.Item>
                            ))}
                          </List>
                        </Box>
                      ) : null}

                      <Divider />
                    </BlockStack>
                  </Card>
                </BlockStack>
              </Card>
            </Layout.Section>
            <Layout.Section>
              <Card>
                <BlockStack gap="400">
                  <InlineStack align="space-between" blockAlign="center">
                    <Text as="h2" variant="headingMd">
                      11) Migrate discounts (coupons)
                    </Text>
                    <InlineStack gap="200">
                      {discountRun?.report_available ? (
                        <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(discountRun)}>
                          Download CSV
                        </Button>
                      ) : null}
                    </InlineStack>
                  </InlineStack>

                  <Text as="p" tone="subdued">
                    Migrate PrestaShop cart rules (coupons) to Shopify discount codes. Migrated fields: Name, Code,
                    Active status, Percentage / Fixed amount, Minimum order amount, Usage limit, Per-customer limit, and validity dates.
                  </Text>

                  {meQuery.data?.needs_reauth && Array.isArray(meQuery.data.missing_scopes) && meQuery.data.missing_scopes.includes('write_discounts') ? (
                    <Banner tone="warning" title="Re-authorization required for discounts">
                      <p>
                        Discount migration needs the <Text as="span" fontWeight="semibold">write_discounts</Text> permission.
                        Open the app from Shopify Admin to approve updated permissions, then run the migration again.
                      </p>
                    </Banner>
                  ) : null}

                  <InlineStack gap="300" align="start" blockAlign="center">
                    <Button
                      loading={previewDiscountMigration.isPending}
                      disabled={!connected || !workerOnline || isDiscountRunning}
                      onClick={() => {
                        setDiscountPreview(null)
                        previewDiscountMigration.mutate({ limit: 10, page: 1 })
                      }}
                    >
                      Preview (dry run)
                    </Button>
                    {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
                    <Tooltip content="Migrate all PrestaShop cart rules as Shopify discount codes.">
                      <Button
                        variant="primary"
                        disabled={!canStartDiscounts}
                        loading={startDiscountMigration.isPending || isDiscountRunning}
                        onClick={() => setConfirmDiscountStartOpen(true)}
                      >
                        Start discount migration
                      </Button>
                    </Tooltip>
                    <Button
                      variant="secondary"
                      disabled={!isDiscountRunning}
                      loading={cancelDiscountMigration.isPending}
                      onClick={() => cancelDiscountMigration.mutate()}
                    >
                      Cancel
                    </Button>
                  </InlineStack>

                  <Modal
                    open={confirmDiscountStartOpen}
                    onClose={() => setConfirmDiscountStartOpen(false)}
                    title="Start discount migration?"
                    primaryAction={{
                      content: 'Start discount migration',
                      destructive: true,
                      onAction: () => {
                        setConfirmDiscountStartOpen(false)
                        startDiscountMigration.mutate()
                      },
                    }}
                    secondaryActions={[{ content: 'Cancel', onAction: () => setConfirmDiscountStartOpen(false) }]}
                  >
                    <Modal.Section>
                      <BlockStack gap="200">
                        <Text as="p">We'll create Shopify discount codes from your PrestaShop cart rules (coupons).</Text>
                        <Text as="p" tone="subdued">Run <Text as="span" fontWeight="semibold">Preview (dry run)</Text> first to review coupon count and field mapping before starting.</Text>
                        <Text as="p" tone="subdued">Coupons with duplicate codes already present in Shopify will be skipped automatically.</Text>
                      </BlockStack>
                    </Modal.Section>
                  </Modal>

                  {discountRun?.status === 'finished' && (discountRun?.succeeded || 0) > 0 ? (
                    <Banner tone="success" title="Discount migration completed">
                      <p>
                        {discountRun.succeeded} coupon{discountRun.succeeded !== 1 ? 's' : ''} migrated successfully.
                        {discountSkippedCount > 0 ? ` ${discountSkippedCount} skipped (already in Shopify).` : ''}
                        {(discountRun.failed || 0) > 0 ? ` ${discountRun.failed} failed — download the CSV report for details.` : ''}
                      </p>
                    </Banner>
                  ) : null}

                  {discountRun?.status === 'finished' && (discountRun?.succeeded || 0) === 0 && discountSkippedCount > 0 ? (
                    <Banner tone="info" title="No new discounts">
                      <p>All {discountSkippedCount} coupons were already present in Shopify and were skipped.</p>
                    </Banner>
                  ) : null}

                  {discountPreview ? (
                    <Card background="bg-surface-secondary">
                      <BlockStack gap="300">
                        <Text as="h3" variant="headingSm">Preview results</Text>
                        <Text as="p" tone="subdued">Total coupons in PrestaShop: <Text as="span" fontWeight="semibold">{discountPreview.total ?? '-'}</Text></Text>
                        {discountPreviewItems.length > 0 ? (
                          <>
                            {/* Column headers */}
                            <div style={{ display: 'grid', gridTemplateColumns: 'auto 1fr 100px 120px 90px 90px', gap: '8px', padding: '6px 10px', background: 'var(--p-color-bg-surface-tertiary)', borderRadius: '6px' }}>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Status</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Name / Code</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Type</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Value</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Min order</Text>
                              <Text as="p" variant="bodySm" fontWeight="semibold" tone="subdued">Limit</Text>
                            </div>
                            {discountPreviewItems.map((it, idx) => (
                              <div key={it.source_id} style={{
                                display: 'grid',
                                gridTemplateColumns: 'auto 1fr 100px 120px 90px 90px',
                                gap: '8px',
                                alignItems: 'center',
                                padding: '8px 10px',
                                borderBottom: idx < discountPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                                background: idx % 2 === 0 ? 'transparent' : 'var(--p-color-bg-surface-secondary)',
                              }}>
                                {it.active
                                  ? <Badge tone="success">Active</Badge>
                                  : <Badge tone="critical">Inactive</Badge>}
                                <BlockStack gap="0">
                                  <Text as="span" fontWeight="semibold" variant="bodyMd">{it.name || '—'}</Text>
                                  <Text as="span" tone="subdued" variant="bodySm">Code: {it.code || '—'}</Text>
                                  {it.date_to && it.date_to !== '0000-00-00 00:00:00'
                                    ? <Text as="span" tone="subdued" variant="bodySm">Expires: {it.date_to.split(' ')[0]}</Text>
                                    : null}
                                </BlockStack>
                                <Text as="span" variant="bodySm">
                                  {it.discount_type === 'percentage' ? 'Percentage' : 'Fixed amount'}
                                </Text>
                                <Text as="span" variant="bodySm" fontWeight="semibold">
                                  {it.discount_type === 'percentage'
                                    ? `${it.reduction_percent}%`
                                    : `${it.reduction_amount > 0 ? it.reduction_amount : '—'}`}
                                </Text>
                                <Text as="span" variant="bodySm">
                                  {it.minimum_amount > 0 ? it.minimum_amount : '—'}
                                </Text>
                                <Text as="span" variant="bodySm">
                                  {it.quantity > 0 ? `${it.quantity} uses` : 'Unlimited'}
                                  {it.quantity_per_user === 1 ? ' · 1/customer' : ''}
                                </Text>
                              </div>
                            ))}
                          </>
                        ) : (
                          <Text as="p" tone="subdued">No coupon codes found in PrestaShop.</Text>
                        )}
                      </BlockStack>
                    </Card>
                  ) : null}

                  <Card background="bg-surface-secondary">
                    <BlockStack gap="200">
                      <Text as="h3" variant="headingSm">Status</Text>
                      <Text as="p">Run: {discountRun ? `#${discountRun.id}` : '—'}</Text>
                      <Text as="p">State: {discountRun ? discountRun.status : '—'}</Text>
                      {discountDurationLabel ? (
                        <Text as="p">{isDiscountRunning ? 'Elapsed: ' : 'Total time: '}{discountDurationLabel}</Text>
                      ) : null}
                      <Text as="p">Processed: {discountRun ? discountRun.processed : 0}</Text>
                      <Text as="p">Succeeded: {discountRun ? discountRun.succeeded : 0}</Text>
                      <Text as="p">Skipped: {discountSkippedCount}</Text>
                      <Text as="p">Failed: {discountRun ? discountRun.failed : 0}</Text>

                      {recentDiscountFailedItems.length > 0 ? (
                        <Box paddingBlockStart="200">
                          <Text as="h4" variant="headingSm">Recent failures</Text>
                          <List type="bullet">
                            {recentDiscountFailedItems.map((it) => (
                              <List.Item key={it.id}>
                                <Text as="span" fontWeight="semibold">{it.source_id}</Text>
                                <Text as="span">{' '}—{' '}
                                  {(() => {
                                    const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                                    const userErrMsg = ctx?.userErrors?.[0]?.message || null
                                    const apiErrMsg = ctx?.errors?.[0]?.message || null
                                    return userErrMsg || apiErrMsg || it.error_message || 'Failed'
                                  })()}
                                </Text>
                              </List.Item>
                            ))}
                          </List>
                        </Box>
                      ) : null}
                    </BlockStack>
                  </Card>
                </BlockStack>
              </Card>
            </Layout.Section>

            <Layout.Section>
              <MarketsMigrationCard
                connected={connected}
                workerOnline={workerOnline}
                marketRun={marketRun}
                isMarketRunning={isMarketRunning}
                marketPreview={marketPreview}
                previewMarketMigration={previewMarketMigration}
                startMarketMigration={startMarketMigration}
                cancelMarketMigration={cancelMarketMigration}
                handleDownloadReport={handleDownloadReport}
                recentMarketFailedItems={recentMarketFailedItems}
                marketSkippedCount={marketSkippedCount}
                marketDurationLabel={marketDurationLabel}
                confirmMarketStartOpen={confirmMarketStartOpen}
                setConfirmMarketStartOpen={setConfirmMarketStartOpen}
              />
            </Layout.Section>
          </>
        )}
      </Layout>
    </Page>
  )

  const toastMarkup = toast ? <Toast content={toast.content} error={toast.error} onDismiss={() => setToast(null)} /> : null

  return (
    <Frame navigation={navigation}>
      {activePage === 'dashboard' ? dashboardContent : migrationContent}
      {toastMarkup}
    </Frame>
  )
}

function MarketsMigrationCard({
  connected,
  workerOnline,
  marketRun,
  isMarketRunning,
  marketPreview,
  previewMarketMigration,
  startMarketMigration,
  cancelMarketMigration,
  handleDownloadReport,
  recentMarketFailedItems,
  marketSkippedCount,
  marketDurationLabel,
  confirmMarketStartOpen,
  setConfirmMarketStartOpen,
}) {
  const [mappingInfoOpen, setMappingInfoOpen] = useState(false)
  // Track which channel IDs the user has selected (null = "all", array = specific subset)
  const [selectedChannelIds, setSelectedChannelIds] = useState(null)

  const marketPreviewItems = Array.isArray(marketPreview?.items) ? marketPreview.items : []
  const canStartMarkets = connected && workerOnline && !isMarketRunning

  // When preview loads, initialise all channels as selected
  const prevPreviewRef = useCallback((items) => {
    if (items && items.length > 0 && selectedChannelIds === null) {
      setSelectedChannelIds(items.map((it) => it.source_id))
    }
  }, [selectedChannelIds])

  // Sync selection state when preview first arrives
  useEffect(() => {
    if (marketPreviewItems.length > 0 && selectedChannelIds === null) {
      setSelectedChannelIds(marketPreviewItems.map((it) => it.source_id))
    }
  }, [marketPreviewItems.length]) // eslint-disable-line react-hooks/exhaustive-deps

  const toggleChannel = useCallback((id) => {
    setSelectedChannelIds((prev) => {
      const current = prev ?? marketPreviewItems.map((it) => it.source_id)
      if (current.includes(id)) {
        return current.filter((x) => x !== id)
      }
      return [...current, id]
    })
  }, [marketPreviewItems])

  const toggleAll = useCallback(() => {
    const allIds = marketPreviewItems.map((it) => it.source_id)
    setSelectedChannelIds((prev) => {
      const current = prev ?? allIds
      return current.length === allIds.length ? [] : allIds
    })
  }, [marketPreviewItems])

  const selectedIds = selectedChannelIds ?? marketPreviewItems.map((it) => it.source_id)
  const allSelected = marketPreviewItems.length > 0 && selectedIds.length === marketPreviewItems.length
  const noneSelected = selectedIds.length === 0

  // Build the payload for start — omit channel_ids if all are selected (migrate all)
  const buildStartPayload = useCallback(() => {
    const allIds = marketPreviewItems.map((it) => it.source_id)
    if (selectedIds.length === allIds.length) {
      return {}  // all selected → no filter needed
    }
    return { channel_ids: selectedIds }
  }, [selectedIds, marketPreviewItems])

  return (
    <Card>
      <BlockStack gap="400">
        <InlineStack align="space-between" blockAlign="center">
          <Text as="h2" variant="headingMd">
            12) Migrate shops (as markets)
          </Text>
          <InlineStack gap="200">
            {marketRun?.report_available ? (
              <Button icon={ImportIcon} variant="tertiary" onClick={() => handleDownloadReport(marketRun)}>
                Download CSV
              </Button>
            ) : null}
          </InlineStack>
        </InlineStack>

        <Text as="p" tone="subdued">
          Replicate PrestaShop storefront Shops as Shopify Markets. For each shop, this will create a Shopify Market (force-reassigning country collisions) and set up a Web Presence (subfolder suffix or custom domain).
        </Text>

        {/* What gets migrated — collapsible */}
        <div style={{ border: '1px solid #c9cccf', borderRadius: '8px', overflow: 'hidden', background: '#f0f7ff' }}>
          <button
            type="button"
            onClick={() => setMappingInfoOpen((v) => !v)}
            style={{
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'space-between',
              width: '100%',
              background: 'none',
              border: 'none',
              cursor: 'pointer',
              padding: '12px 16px',
              textAlign: 'left',
            }}
          >
            <span style={{ display: 'flex', alignItems: 'center', gap: '8px', fontWeight: 600, fontSize: '14px', color: '#0070c0' }}>
              <span>ℹ</span> What gets migrated
            </span>
            <span style={{ fontSize: '12px', color: '#6d7175', transform: mappingInfoOpen ? 'rotate(180deg)' : 'rotate(0deg)', transition: 'transform 0.2s', display: 'inline-block' }}>▼</span>
          </button>
          {mappingInfoOpen && (
            <div style={{ padding: '0 16px 12px 16px', borderTop: '1px solid #c9cccf' }}>
              <List type="bullet">
                <List.Item><strong>Storefront Shops</strong> — each shop is migrated as a distinct Shopify Market.</List.Item>
                <List.Item><strong>Primary Country</strong> — the shop's default country is assigned as the market region condition (pulling it from any other Shopify market if it's already assigned there).</List.Item>
                <List.Item><strong>Primary Locale</strong> — the shop's default language/locale is mapped to the market default locale.</List.Item>
                <List.Item><strong>Storefront URLs</strong> — automatically mapped to subfolders (e.g. <code>/demo</code>) on your primary domain, or mapped to custom domains if the domain is already added in Shopify settings.</List.Item>
              </List>
            </div>
          )}
        </div>

        <InlineStack gap="300" align="start" blockAlign="center">
          <Button
            loading={previewMarketMigration.isPending}
            disabled={!connected || !workerOnline || isMarketRunning}
            onClick={() => {
              setSelectedChannelIds(null)
              previewMarketMigration.mutate({ limit: 100, page: 1 })
            }}
          >
            Preview (dry run)
          </Button>
          {!workerOnline ? <Text as="span" tone="subdued">Queue worker offline</Text> : null}
          <Button
            variant="primary"
            disabled={!canStartMarkets || noneSelected}
            loading={startMarketMigration.isPending || isMarketRunning}
            onClick={() => setConfirmMarketStartOpen(true)}
          >
            {marketPreviewItems.length > 0 && !allSelected
              ? `Start migration (${selectedIds.length} of ${marketPreviewItems.length})`
              : 'Start market migration'}
          </Button>
          <Button
            variant="secondary"
            disabled={!isMarketRunning}
            loading={cancelMarketMigration.isPending}
            onClick={() => cancelMarketMigration.mutate()}
          >
            Cancel
          </Button>
        </InlineStack>

        {/* Channel selector — shown after preview and only while not running */}
        {marketPreviewItems.length > 0 && !isMarketRunning && !startMarketMigration.isPending ? (
          <Box>
            <BlockStack gap="200">
              <InlineStack gap="300" align="space-between" blockAlign="center">
                <Text as="h3" variant="headingSm">
                  Select Shops to migrate
                </Text>
                <Button size="slim" variant="plain" onClick={toggleAll}>
                  {allSelected ? 'Deselect all' : 'Select all'}
                </Button>
              </InlineStack>

              <div style={{
                border: '1px solid var(--p-color-border-subdued)',
                borderRadius: '8px',
                overflow: 'hidden',
              }}>
                {marketPreviewItems.map((it, idx) => {
                  const checked = selectedIds.includes(it.source_id)
                  return (
                    <label
                      key={it.source_id}
                      htmlFor={`ch-${it.source_id}`}
                      style={{
                        display: 'grid',
                        gridTemplateColumns: 'auto 1fr auto',
                        gap: '12px',
                        alignItems: 'center',
                        padding: '12px 16px',
                        cursor: 'pointer',
                        background: checked
                          ? 'rgba(26,127,90,0.06)'
                          : idx % 2 === 0 ? 'var(--p-color-bg-surface)' : 'var(--p-color-bg-surface-secondary)',
                        borderBottom: idx < marketPreviewItems.length - 1 ? '1px solid var(--p-color-border-subdued)' : 'none',
                        transition: 'background 0.15s',
                      }}
                    >
                      <input
                        id={`ch-${it.source_id}`}
                        type="checkbox"
                        checked={checked}
                        onChange={() => toggleChannel(it.source_id)}
                        style={{ accentColor: '#1a7f5a', width: '16px', height: '16px', cursor: 'pointer', flexShrink: 0 }}
                      />
                      <div>
                        <Text as="p" variant="bodyMd" fontWeight={checked ? 'semibold' : 'regular'}>
                          {it.name || it.source_id}
                        </Text>
                        <Text as="p" variant="bodySm" tone="subdued">
                          Country: {it.default_country} · Locale: {it.default_locale} · {it.domains} domain{it.domains !== 1 ? 's' : ''}
                        </Text>
                      </div>
                      <Text as="span" variant="bodySm" tone="subdued">
                        <code style={{ fontSize: '12px', background: 'var(--p-color-bg-surface-secondary)', padding: '2px 6px', borderRadius: '4px' }}>
                          {it.proposed_subfolder}
                        </code>
                      </Text>
                    </label>
                  )
                })}
              </div>

              {noneSelected && (
                <Banner tone="warning">
                  <p>No shops selected. Select at least one shop to start migration.</p>
                </Banner>
              )}
              {!allSelected && !noneSelected && (
                <Text as="p" tone="subdued" variant="bodySm">
                  {selectedIds.length} of {marketPreviewItems.length} shops selected for migration
                </Text>
              )}
            </BlockStack>
          </Box>
        ) : null}

        {marketRun ? (
          <Card background="bg-surface-secondary">
            <BlockStack gap="200">
              <Text as="h3" variant="headingSm">
                Status
              </Text>
              <Text as="p">Run: #{marketRun.id}</Text>
              <Text as="p">State: {marketRun.status}</Text>
              {marketDurationLabel ? (
                <Text as="p">
                  {isMarketRunning ? 'Elapsed: ' : 'Total time: '}
                  {marketDurationLabel}
                </Text>
              ) : null}
              <Text as="p">Processed: {marketRun.processed ?? 0}</Text>
              <Text as="p">Succeeded: {marketRun.succeeded ?? 0}</Text>
              <Text as="p">Failed: {marketRun.failed ?? 0}</Text>
              <Text as="p">Skipped: {marketSkippedCount}</Text>

              {recentMarketFailedItems.length > 0 ? (
                <Box paddingBlockStart="200">
                  <Text as="h4" variant="headingSm">
                    Recent failures
                  </Text>
                  <List type="bullet">
                    {recentMarketFailedItems.map((it) => (
                      <List.Item key={it.id}>
                        <Text as="span" fontWeight="semibold">
                          {it.source_id}
                        </Text>
                        <Text as="span">
                          {' '}—{' '}
                          {(() => {
                            const ctx = it?.error_context && typeof it.error_context === 'object' ? it.error_context : null
                            const userErrMsg = ctx?.userErrors?.[0]?.message || null
                            return userErrMsg || it.error_message || 'Failed'
                          })()}
                        </Text>
                      </List.Item>
                    ))}
                  </List>
                </Box>
              ) : null}
            </BlockStack>
          </Card>
        ) : null}
      </BlockStack>

      <Modal
        open={confirmMarketStartOpen}
        onClose={() => setConfirmMarketStartOpen(false)}
        title="Ready to start sales channel migration?"
        primaryAction={{
          content: 'Start market migration',
          destructive: true,
          onAction: () => {
            setConfirmMarketStartOpen(false)
            startMarketMigration.mutate(buildStartPayload())
          },
        }}
        secondaryActions={[
          {
            content: 'Cancel',
            onAction: () => setConfirmMarketStartOpen(false),
          },
        ]}
      >
        <Modal.Section>
          <Text as="p">
            {allSelected
              ? 'This will migrate all PrestaShop storefront Shops as Shopify Markets.'
              : `This will migrate ${selectedIds.length} of ${marketPreviewItems.length} selected PrestaShop Shop${selectedIds.length !== 1 ? 's' : ''} as Shopify Markets.`}
          </Text>
          {!allSelected && selectedIds.length > 0 ? (
            <Box paddingBlockStart="200">
              <Text as="p" variant="bodySm" tone="subdued">Selected: {
                marketPreviewItems
                  .filter((it) => selectedIds.includes(it.source_id))
                  .map((it) => it.name || it.source_id)
                  .join(', ')
              }</Text>
            </Box>
          ) : null}
          <Box paddingBlockStart="200">
            <Banner tone="info" title="Important considerations">
              <List>
                <List.Item>Country assignments will be forced (colliding assignments will be moved to the new markets).</List.Item>
                <List.Item>Web presence URLs will fall back to subfolders if domain is not pre-registered in Shopify.</List.Item>
              </List>
            </Banner>
          </Box>
        </Modal.Section>
      </Modal>
    </Card>
  )
}

export default App
