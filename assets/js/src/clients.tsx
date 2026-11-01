import React, { useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import {
  Alert,
  Button,
  Flex,
  Form,
  Input,
  InputNumber,
  InputPassword,
  Modal,
  Select,
  Tag,
  Text,
  TextArea,
  useAlertModal
} from '@pimcore/studio-ui-bundle/components'
import {
  type ApiClient,
  type ApiClientTestResult,
  type ClientAuthType,
  useDeleteApiClientMutation,
  useGetApiClientsQuery,
  useSaveApiClientMutation,
  useTestApiClientMutation
} from './api'

interface ClientFormValues {
  name: string
  label: string
  baseUrl: string
  authType: ClientAuthType
  headerName: string
  username: string
  tokenUrl: string
  clientId: string
  scope: string
  secret: string
  headers: string
  timeout: number
  testPath: string
}

// The secret field of each auth type (write-only: stored values are never sent to the browser)
const secretField: Record<ClientAuthType, string | null> = {
  none: null,
  api_key: 'apiKey',
  bearer: 'token',
  basic: 'password',
  oauth2_client_credentials: 'clientSecret'
}

const emptyValues: ClientFormValues = {
  name: '',
  label: '',
  baseUrl: 'https://',
  authType: 'none',
  headerName: 'X-API-Key',
  username: '',
  tokenUrl: '/oauth/token',
  clientId: '',
  scope: '',
  secret: '',
  headers: '',
  timeout: 30,
  testPath: ''
}

const toFormValues = (client: ApiClient): ClientFormValues => ({
  ...emptyValues,
  name: client.name,
  label: client.label,
  baseUrl: client.baseUrl,
  authType: client.authType,
  headerName: client.options.headerName ?? emptyValues.headerName,
  username: client.options.username ?? '',
  tokenUrl: client.options.tokenUrl ?? emptyValues.tokenUrl,
  clientId: client.options.clientId ?? '',
  scope: client.options.scope ?? '',
  headers: Object.entries(client.headers).map(([key, value]) => `${key}: ${value}`).join('\n'),
  timeout: client.timeout,
  testPath: client.testPath
})

const parseHeaders = (value: string): Record<string, string> => {
  const headers: Record<string, string> = {}

  for (const line of value.split(/\r?\n/)) {
    const index = line.indexOf(':')
    if (index > 0) {
      headers[line.slice(0, index).trim()] = line.slice(index + 1).trim()
    }
  }

  return headers
}

const errorMessage = (error: unknown, fallback: string): string => {
  const data = (error as { data?: { message?: unknown, detail?: unknown } })?.data
  const message = data?.message ?? data?.detail

  return typeof message === 'string' && message !== '' ? message : fallback
}

export const ApiClientsModal = ({ open, onClose }: { open: boolean, onClose: () => void }): React.JSX.Element => {
  const { t } = useTranslation()
  const alertModal = useAlertModal()
  const [form] = Form.useForm<ClientFormValues>()
  const { data } = useGetApiClientsQuery(undefined, { skip: !open })
  const [saveClient, { isLoading: saving }] = useSaveApiClientMutation()
  const [deleteClient] = useDeleteApiClientMutation()
  const [testClient, { isLoading: testing }] = useTestApiClientMutation()
  const [editing, setEditing] = useState<ApiClient | 'new' | null>(null)
  const [error, setError] = useState('')
  const [testResult, setTestResult] = useState<{ name: string, result: ApiClientTestResult } | null>(null)
  const authType = Form.useWatch('authType', form) ?? 'none'
  const canEdit = data?.canEdit ?? false
  const clients = data?.items ?? []

  useEffect(() => {
    if (editing === 'new') {
      form.setFieldsValue(emptyValues)
    } else if (editing !== null) {
      form.setFieldsValue(toFormValues(editing))
    }
    setError('')
  }, [editing, form])

  const save = async (): Promise<void> => {
    setError('')

    try {
      const values = await form.validateFields()
      const field = secretField[values.authType]
      const options: Record<string, string> = {
        api_key: { headerName: values.headerName },
        basic: { username: values.username },
        oauth2_client_credentials: { tokenUrl: values.tokenUrl, clientId: values.clientId, scope: values.scope }
      }[values.authType as string] ?? {}

      await saveClient({
        name: values.name.trim(),
        label: values.label,
        baseUrl: values.baseUrl.trim(),
        authType: values.authType,
        options,
        headers: parseHeaders(values.headers ?? ''),
        credentials: field !== null && values.secret !== '' ? { [field]: values.secret } : {},
        timeout: values.timeout,
        testPath: values.testPath
      }).unwrap()

      setEditing(null)
    } catch (saveError) {
      setError(errorMessage(saveError, t('data-hub-php-adapter.clients-error')))
    }
  }

  const remove = (client: ApiClient): void => {
    alertModal.warn({
      title: t('data-hub-php-adapter.clients-delete'),
      content: t('data-hub-php-adapter.clients-delete-confirm', { name: client.name }),
      okButtonProps: { danger: true },
      onOk: async () => {
        try {
          await deleteClient(client.name).unwrap()
        } catch (deleteError) {
          setError(errorMessage(deleteError, t('data-hub-php-adapter.clients-error')))
        }
      }
    })
  }

  const test = async (name: string): Promise<void> => {
    setTestResult(null)

    try {
      setTestResult({ name, result: await testClient(name).unwrap() })
    } catch (testError) {
      setError(errorMessage(testError, t('data-hub-php-adapter.clients-error')))
    }
  }

  const isExisting = editing !== null && editing !== 'new'
  const storedSecret = isExisting && editing.authType === authType && secretField[authType] !== null &&
    editing.storedCredentials.includes(secretField[authType] ?? '')

  return (
    <Modal
      footer={ null }
      open={ open }
      size="L"
      title={ t('data-hub-php-adapter.clients') }
      onCancel={ () => { setEditing(null); onClose() } }
    >
      <Flex vertical gap={ 12 }>
        <Text type="secondary">{ t('data-hub-php-adapter.clients-help') }</Text>
        { !canEdit && <Alert showIcon type="info" message={ t('data-hub-php-adapter.clients-readonly') } /> }
        { error !== '' && <Alert showIcon closable type="error" message={ error } onClose={ () => { setError('') } } /> }

        { editing === null && (
          <Flex vertical gap={ 8 }>
            { clients.length === 0 && <Text type="secondary">{ t('data-hub-php-adapter.clients-empty') }</Text> }
            { clients.map(client => (
              <Flex key={ client.name } vertical gap={ 4 }>
                <Flex align="center" gap={ 8 } justify="space-between" wrap="wrap">
                  <Flex align="center" gap={ 8 } wrap="wrap">
                    <Text strong>{ client.label }</Text>
                    <Text code copyable={ { text: `$context->client('${client.name}')` } }>{ client.name }</Text>
                    <Tag>{ t(`data-hub-php-adapter.auth.${client.authType}`) }</Tag>
                    <Text type="secondary">{ client.baseUrl }</Text>
                  </Flex>
                  { canEdit && (
                    <Flex gap={ 4 }>
                      <Button loading={ testing && testResult === null } size="small" onClick={ () => { void test(client.name) } }>
                        { t('data-hub-php-adapter.clients-test') }
                      </Button>
                      <Button size="small" onClick={ () => { setEditing(client) } }>{ t('data-hub-php-adapter.clients-edit') }</Button>
                      <Button danger size="small" onClick={ () => { remove(client) } }>{ t('data-hub-php-adapter.clients-delete') }</Button>
                    </Flex>
                  ) }
                </Flex>
                { testResult?.name === client.name && (
                  <Alert
                    showIcon
                    type={ testResult.result.success ? 'success' : 'error' }
                    message={ `${testResult.result.message} · ${testResult.result.durationMs} ms` }
                  />
                ) }
              </Flex>
            )) }
            { canEdit && (
              <Flex>
                <Button type="primary" onClick={ () => { setEditing('new') } }>{ t('data-hub-php-adapter.clients-add') }</Button>
              </Flex>
            ) }
          </Flex>
        ) }

        { editing !== null && (
          <Form form={ form } layout="vertical">
            <Flex gap={ 16 } wrap="wrap">
              <Form.Item
                label={ t('data-hub-php-adapter.clients-name') }
                name="name"
                extra={ t('data-hub-php-adapter.clients-name-help') }
                rules={ [{ required: true, pattern: /^[a-z0-9][a-z0-9_-]{0,63}$/, message: t('data-hub-php-adapter.clients-name-invalid') }] }
              >
                <Input disabled={ isExisting } style={ { minWidth: 200 } } />
              </Form.Item>
              <Form.Item label={ t('data-hub-php-adapter.clients-label') } name="label">
                <Input style={ { minWidth: 240 } } />
              </Form.Item>
            </Flex>
            <Form.Item label={ t('data-hub-php-adapter.clients-base-url') } name="baseUrl" rules={ [{ required: true, type: 'url' }] }>
              <Input placeholder="https://shop.example.com/api" />
            </Form.Item>
            <Form.Item label={ t('data-hub-php-adapter.clients-auth') } name="authType">
              <Select
                options={ (['none', 'api_key', 'bearer', 'basic', 'oauth2_client_credentials'] as ClientAuthType[])
                  .map(value => ({ value, label: t(`data-hub-php-adapter.auth.${value}`) })) }
              />
            </Form.Item>

            { authType === 'api_key' && (
              <Form.Item label={ t('data-hub-php-adapter.clients-header-name') } name="headerName">
                <Input />
              </Form.Item>
            ) }
            { authType === 'basic' && (
              <Form.Item label={ t('data-hub-php-adapter.clients-username') } name="username" rules={ [{ required: true }] }>
                <Input autoComplete="off" />
              </Form.Item>
            ) }
            { authType === 'oauth2_client_credentials' && (
              <>
                <Form.Item label={ t('data-hub-php-adapter.clients-token-url') } name="tokenUrl" rules={ [{ required: true }] } extra={ t('data-hub-php-adapter.clients-token-url-help') }>
                  <Input />
                </Form.Item>
                <Flex gap={ 16 } wrap="wrap">
                  <Form.Item label={ t('data-hub-php-adapter.clients-client-id') } name="clientId" rules={ [{ required: true }] }>
                    <Input autoComplete="off" style={ { minWidth: 240 } } />
                  </Form.Item>
                  <Form.Item label={ t('data-hub-php-adapter.clients-scope') } name="scope">
                    <Input style={ { minWidth: 200 } } />
                  </Form.Item>
                </Flex>
              </>
            ) }
            { secretField[authType] !== null && (
              <Form.Item
                label={ t(`data-hub-php-adapter.clients-secret.${authType}`) }
                name="secret"
                extra={ storedSecret ? t('data-hub-php-adapter.clients-secret-stored') : undefined }
                rules={ storedSecret ? [] : [{ required: true }] }
              >
                <InputPassword autoComplete="new-password" placeholder={ storedSecret ? '••••••••' : '' } />
              </Form.Item>
            ) }

            <Form.Item label={ t('data-hub-php-adapter.clients-headers') } name="headers" extra={ t('data-hub-php-adapter.clients-headers-help') }>
              <TextArea autoSize={ { minRows: 2, maxRows: 6 } } placeholder="Accept: application/json" />
            </Form.Item>
            <Flex gap={ 16 } wrap="wrap">
              <Form.Item label={ t('data-hub-php-adapter.clients-timeout') } name="timeout">
                <InputNumber max={ 600 } min={ 1 } />
              </Form.Item>
              <Form.Item label={ t('data-hub-php-adapter.clients-test-path') } name="testPath" extra={ t('data-hub-php-adapter.clients-test-path-help') }>
                <Input placeholder="api/_info/version" style={ { minWidth: 260 } } />
              </Form.Item>
            </Flex>

            <Flex gap={ 8 } justify="flex-end">
              <Button onClick={ () => { setEditing(null) } }>{ t('data-hub-php-adapter.clients-cancel') }</Button>
              <Button loading={ saving } type="primary" onClick={ () => { void save() } }>{ t('data-hub-php-adapter.save') }</Button>
            </Flex>
          </Form>
        ) }
      </Flex>
    </Modal>
  )
}
