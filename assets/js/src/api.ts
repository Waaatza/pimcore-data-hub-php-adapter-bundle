import { api, getPrefix } from '@pimcore/studio-ui-bundle/api'

export type ExportFormat = 'csv' | 'json' | 'none'

export interface ElementReference {
  id: number
  path: string
}

export interface ObjectSelection {
  classIds: string[]
  folders: ElementReference[]
  includeSubfolders: boolean
  onlyPublished: boolean
  condition: string
  objects: ElementReference[]
}

export interface ObjectPreview {
  count: number
  sample: ElementReference[]
}

export interface DataObjectClass {
  id: string
  name: string
}

export type ClientAuthType = 'none' | 'api_key' | 'bearer' | 'basic' | 'oauth2_client_credentials'

export interface ApiClient {
  name: string
  label: string
  baseUrl: string
  authType: ClientAuthType
  options: Record<string, string>
  headers: Record<string, string>
  timeout: number
  testPath: string
  storedCredentials: string[]
  modifiedAt: number
  modifiedBy: string | null
}

export interface ApiClientSave {
  name: string
  label: string
  baseUrl: string
  authType: ClientAuthType
  options: Record<string, string>
  headers: Record<string, string>
  credentials: Record<string, string>
  timeout: number
  testPath: string
}

export interface ApiClientTestResult {
  success: boolean
  status: number | null
  durationMs: number
  message: string
}

export interface PhpExportGeneralConfiguration {
  active: boolean
  description: string
  group: string
  modificationDate: number
  [key: string]: unknown
}

export interface PhpExportSettings {
  code: string
  format: ExportFormat
  csvDelimiter: string
  schedule: string
  scheduleUpdatedAt: number | null
  codeModifiedBy: string | null
  codeModifiedAt: number | null
  objects: ObjectSelection
}

export interface PhpExportConfiguration {
  name: string
  general: PhpExportGeneralConfiguration
  security: {
    method?: string
    apikey?: string | string[]
    [key: string]: unknown
  }
  php: PhpExportSettings
  permissions: unknown
  workspaces: unknown
}

export interface PhpExportResponse {
  configuration: PhpExportConfiguration
  modificationDate: number
  canEditCode: boolean
}

export interface PhpExportUpdate {
  name: string
  general: Pick<PhpExportGeneralConfiguration, 'active' | 'description' | 'group' | 'modificationDate'>
  security: PhpExportConfiguration['security']
  php: Partial<Pick<PhpExportSettings, 'code' | 'format' | 'csvDelimiter' | 'schedule' | 'objects'>>
}

export type RunStatus = 'queued' | 'running' | 'succeeded' | 'failed'

export interface PhpExportRun {
  id: number
  trigger: 'manual' | 'http' | 'schedule'
  status: RunStatus
  user: string | null
  createdAt: number
  startedAt: number | null
  finishedAt: number | null
  rowCount: number | null
  fileSize: number | null
  hasFile: boolean
  error: string | null
  log: string | null
}

const baseUrl = (): string => `${getPrefix()}/bundle/data-hub-php-adapter`

export const runFileUrl = (id: number): string => `${baseUrl()}/runs/${id}/file`

const adapterApi = api
  .enhanceEndpoints({ addTagTypes: ['DataHubPhpExportRuns', 'DataHubPhpApiClients'] })
  .injectEndpoints({
    endpoints: (builder) => ({
      getPhpExportConfiguration: builder.query<PhpExportResponse, string>({
        query: (name) => `${baseUrl()}/config/${encodeURIComponent(name)}`
      }),
      updatePhpExportConfiguration: builder.mutation<PhpExportResponse, PhpExportUpdate>({
        query: ({ name, general, security, php }) => ({
          url: `${baseUrl()}/config/${encodeURIComponent(name)}`,
          method: 'PUT',
          body: { general, security, php }
        })
      }),
      deletePhpExportConfiguration: builder.mutation<void, string>({
        query: (name) => ({
          url: `${baseUrl()}/config/${encodeURIComponent(name)}`,
          method: 'DELETE'
        })
      }),
      getPhpExportRuns: builder.query<{ items: PhpExportRun[] }, string>({
        query: (name) => `${baseUrl()}/config/${encodeURIComponent(name)}/runs`,
        providesTags: (_result, _error, name) => [{ type: 'DataHubPhpExportRuns', id: name }]
      }),
      startPhpExportRun: builder.mutation<PhpExportRun, string>({
        query: (name) => ({
          url: `${baseUrl()}/config/${encodeURIComponent(name)}/runs`,
          method: 'POST'
        }),
        invalidatesTags: (_result, _error, name) => [{ type: 'DataHubPhpExportRuns', id: name }]
      }),
      getDataObjectClasses: builder.query<{ items: DataObjectClass[] }, void>({
        query: () => `${baseUrl()}/classes`
      }),
      previewPhpExportObjects: builder.mutation<ObjectPreview, { name: string, objects: ObjectSelection }>({
        query: ({ name, objects }) => ({
          url: `${baseUrl()}/config/${encodeURIComponent(name)}/objects/preview`,
          method: 'POST',
          body: { objects }
        })
      }),
      getApiClients: builder.query<{ items: ApiClient[], canEdit: boolean }, void>({
        query: () => `${baseUrl()}/clients`,
        providesTags: ['DataHubPhpApiClients']
      }),
      saveApiClient: builder.mutation<{ items: ApiClient[], canEdit: boolean }, ApiClientSave>({
        query: ({ name, ...body }) => ({
          url: `${baseUrl()}/clients/${encodeURIComponent(name)}`,
          method: 'PUT',
          body
        }),
        invalidatesTags: ['DataHubPhpApiClients']
      }),
      deleteApiClient: builder.mutation<void, string>({
        query: (name) => ({
          url: `${baseUrl()}/clients/${encodeURIComponent(name)}`,
          method: 'DELETE'
        }),
        invalidatesTags: ['DataHubPhpApiClients']
      }),
      testApiClient: builder.mutation<ApiClientTestResult, string>({
        query: (name) => ({
          url: `${baseUrl()}/clients/${encodeURIComponent(name)}/test`,
          method: 'POST'
        })
      })
    })
  })

export const {
  useGetPhpExportConfigurationQuery,
  useUpdatePhpExportConfigurationMutation,
  useDeletePhpExportConfigurationMutation,
  useGetPhpExportRunsQuery,
  useStartPhpExportRunMutation,
  useGetDataObjectClassesQuery,
  usePreviewPhpExportObjectsMutation,
  useGetApiClientsQuery,
  useSaveApiClientMutation,
  useDeleteApiClientMutation,
  useTestApiClientMutation
} = adapterApi
