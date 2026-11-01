import React, { useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import {
  Alert,
  Button,
  CodeEditor,
  Content,
  Divider,
  Flex,
  Form,
  FormattedDateTime,
  Input,
  Select,
  Switch,
  Text,
  TextArea,
  Title,
  useAlertModal
} from '@pimcore/studio-ui-bundle/components'
import {
  type ExportFormat,
  type PhpExportConfiguration,
  useDeletePhpExportConfigurationMutation,
  useGetPhpExportConfigurationQuery,
  useStartPhpExportRunMutation,
  useUpdatePhpExportConfigurationMutation
} from './api'
import { PhpExportRuns } from './runs'
import { ApiClientsModal } from './clients'
import { ObjectSelectionSection, type ObjectSelectionFormValues, fromObjectFormValues, toObjectFormValues } from './objects'

export interface DataHubAdapterDetailViewProps {
  configName: string
  configId: string
  isActive: boolean
  hasStudioColumnConfig: boolean
  onChange: (isDirty: boolean) => void
  onDelete: () => void
}

interface FormValues {
  active: boolean
  description: string
  group: string
  code: string
  format: ExportFormat
  csvDelimiter: string
  schedule: string
  objectSelection: ObjectSelectionFormValues
  allowAnonymous: boolean
  apiKeys: string
}

const CODE_PLACEHOLDER = `// Zeilen mit yield zurückgeben, z.B. für die unten gewählten Objekte:
foreach ($context->objects() as $object) {
    yield [
        'id' => $object->getId(),
        'key' => $object->getKey(),
    ];
}

// Fremdsystem über einen konfigurierten API-Client ansprechen:
// $context->client('shop')->request('POST', 'api/products', ['json' => $row]);`

const splitApiKeys = (value: string): string[] => value
  .split(/\r?\n/)
  .map(key => key.trim())
  .filter(key => key !== '')

const toFormValues = (configuration: PhpExportConfiguration): FormValues => {
  const security = configuration.security ?? {}
  const keys = security.apikey
  const apiKeys = Array.isArray(keys) ? keys.join('\n') : (typeof keys === 'string' ? keys : '')

  return {
    active: configuration.general?.active ?? false,
    description: configuration.general?.description ?? '',
    group: configuration.general?.group ?? '',
    code: configuration.php?.code ?? '',
    format: configuration.php?.format ?? 'csv',
    csvDelimiter: configuration.php?.csvDelimiter ?? ';',
    schedule: configuration.php?.schedule ?? '',
    objectSelection: toObjectFormValues(configuration.php?.objects),
    allowAnonymous: security.method === 'none',
    apiKeys
  }
}

const errorMessage = (error: unknown, fallback: string): string => {
  const data = (error as { data?: { message?: unknown, error?: unknown, detail?: unknown } })?.data

  for (const value of [data?.message, data?.detail, data?.error]) {
    if (typeof value === 'string' && value !== '') {
      return value
    }
  }

  return fallback
}

export const PhpAdapterDetailView = ({ configName, onChange, onDelete }: DataHubAdapterDetailViewProps): React.JSX.Element => {
  const { t } = useTranslation()
  const alertModal = useAlertModal()
  const [form] = Form.useForm<FormValues>()
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [saving, setSaving] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [dirty, setDirty] = useState(false)
  const [clientsOpen, setClientsOpen] = useState(false)
  const { data, error: loadError, isFetching, refetch } = useGetPhpExportConfigurationQuery(configName)
  const [updateConfiguration] = useUpdatePhpExportConfigurationMutation()
  const [deleteConfiguration] = useDeletePhpExportConfigurationMutation()
  const [startRun, { isLoading: starting }] = useStartPhpExportRunMutation()
  const allowAnonymous = Form.useWatch('allowAnonymous', form) ?? false
  const format = Form.useWatch('format', form) ?? 'csv'

  const markDirty = (isDirty: boolean): void => {
    setDirty(isDirty)
    onChange(isDirty)
  }

  useEffect(() => {
    if (data !== undefined) {
      form.setFieldsValue(toFormValues(data.configuration))
      markDirty(false)
    }
  }, [data, form])

  const save = async (): Promise<void> => {
    if (data === undefined) {
      return
    }

    setSaving(true)
    setError('')
    setNotice('')

    try {
      const values = await form.validateFields()
      const result = await updateConfiguration({
        name: configName,
        general: {
          active: values.active,
          description: values.description,
          group: values.group,
          modificationDate: data.configuration.general.modificationDate
        },
        security: values.allowAnonymous
          ? { method: 'none' }
          : { method: 'datahub_apikey', apikey: splitApiKeys(values.apiKeys) },
        php: {
          ...(data.canEditCode ? { code: values.code } : {}),
          format: values.format,
          csvDelimiter: values.csvDelimiter,
          schedule: values.schedule.trim(),
          objects: fromObjectFormValues(values.objectSelection)
        }
      }).unwrap()

      form.setFieldsValue(toFormValues(result.configuration))
      markDirty(false)
      setNotice(t('data-hub-php-adapter.saved'))
      void refetch()
    } catch (saveError) {
      setError(errorMessage(saveError, t('data-hub-php-adapter.error')))
    } finally {
      setSaving(false)
    }
  }

  const run = async (): Promise<void> => {
    setError('')
    setNotice('')

    try {
      await startRun(configName).unwrap()
      setNotice(t('data-hub-php-adapter.run-queued'))
    } catch (runError) {
      setError(errorMessage(runError, t('data-hub-php-adapter.run-error')))
    }
  }

  const remove = (): void => {
    alertModal.warn({
      title: t('data-hub-php-adapter.delete'),
      content: t('data-hub-php-adapter.delete-confirm'),
      okButtonProps: { danger: true },
      onOk: async () => {
        setDeleting(true)
        setError('')

        try {
          await deleteConfiguration(configName).unwrap()
          onDelete()
        } catch (deleteError) {
          setError(errorMessage(deleteError, t('data-hub-php-adapter.error')))
        } finally {
          setDeleting(false)
        }
      }
    })
  }

  if (loadError !== undefined) {
    return (
      <Content padded>
        <Alert
          showIcon
          type="error"
          message={ t('data-hub-php-adapter.error') }
          description={ errorMessage(loadError, t('data-hub-php-adapter.error')) }
        />
      </Content>
    )
  }

  if (data === undefined) {
    return <Content padded loading={ isFetching } />
  }

  const configuration = data.configuration
  const endpointUrl = `${window.location.origin}/datahub/php/${encodeURIComponent(configName)}`
  const hasCode = (configuration.php?.code ?? '').trim() !== ''

  return (
    <Content padded>
      <Flex vertical gap={ 12 }>
        <Flex align="center" justify="space-between">
          <Title level={ 4 }>{ t('data-hub-php-adapter.title') }</Title>
          <Flex gap={ 8 }>
            <Button onClick={ () => { setClientsOpen(true) } }>{ t('data-hub-php-adapter.clients') }</Button>
            <Button
              disabled={ !hasCode || dirty }
              loading={ starting }
              title={ dirty ? t('data-hub-php-adapter.run-save-first') : undefined }
              type="primary"
              onClick={ () => { void run() } }
            >
              { t('data-hub-php-adapter.run') }
            </Button>
          </Flex>
        </Flex>
        <ApiClientsModal open={ clientsOpen } onClose={ () => { setClientsOpen(false) } } />

        { !configuration.general.active && (
          <Alert showIcon type="info" message={ t('data-hub-php-adapter.inactive') } />
        ) }
        { error !== '' && <Alert showIcon closable type="error" message={ error } onClose={ () => { setError('') } } /> }
        { notice !== '' && <Alert showIcon closable type="success" message={ notice } onClose={ () => { setNotice('') } } /> }

        <Form
          form={ form }
          layout="vertical"
          onValuesChange={ () => { markDirty(form.isFieldsTouched()) } }
        >
          <Flex vertical gap={ 8 }>
            <Form.Item label={ t('data-hub-php-adapter.active') } name="active" valuePropName="checked" extra={ t('data-hub-php-adapter.active-help') }>
              <Switch />
            </Form.Item>
            <Form.Item label={ t('data-hub-php-adapter.description') } name="description">
              <TextArea autoSize={ { minRows: 2, maxRows: 4 } } maxLength={ 500 } />
            </Form.Item>
            <Form.Item label={ t('data-hub-php-adapter.group') } name="group">
              <Input maxLength={ 120 } />
            </Form.Item>

            <Divider />
            <Title level={ 5 }>{ t('data-hub-php-adapter.code') }</Title>
            { !data.canEditCode && <Alert showIcon type="info" message={ t('data-hub-php-adapter.code-readonly') } /> }
            <Form.Item name="code" extra={ t('data-hub-php-adapter.code-help') }>
              <CodeEditor
                lineWrapping={ false }
                minHeight="320px"
                placeholder={ CODE_PLACEHOLDER }
                preset="text"
                readOnly={ !data.canEditCode }
              />
            </Form.Item>
            { configuration.php?.codeModifiedBy !== null && configuration.php?.codeModifiedAt !== null && (
              <Text type="secondary">
                { t('data-hub-php-adapter.code-modified', { user: configuration.php.codeModifiedBy }) }{ ' ' }
                <FormattedDateTime timestamp={ configuration.php.codeModifiedAt } />
              </Text>
            ) }

            <Divider />
            <ObjectSelectionSection canEditCondition={ data.canEditCode } configName={ configName } />

            <Divider />
            <Title level={ 5 }>{ t('data-hub-php-adapter.output') }</Title>
            <Flex gap={ 16 } wrap="wrap">
              <Form.Item label={ t('data-hub-php-adapter.format') } name="format">
                <Select style={ { minWidth: 160 } } options={ [
                  { value: 'csv', label: 'CSV' },
                  { value: 'json', label: 'JSON' },
                  { value: 'none', label: t('data-hub-php-adapter.format-none') }
                ] } />
              </Form.Item>
              { format === 'csv' && (
                <Form.Item label={ t('data-hub-php-adapter.csv-delimiter') } name="csvDelimiter">
                  <Select
                    style={ { minWidth: 160 } }
                    options={ [
                      { value: ';', label: t('data-hub-php-adapter.delimiter.semicolon') },
                      { value: ',', label: t('data-hub-php-adapter.delimiter.comma') },
                      { value: '\t', label: t('data-hub-php-adapter.delimiter.tab') }
                    ] }
                  />
                </Form.Item>
              ) }
              <Form.Item label={ t('data-hub-php-adapter.schedule') } name="schedule" extra={ t('data-hub-php-adapter.schedule-help') }>
                <Input placeholder="0 3 * * *" style={ { minWidth: 200 } } />
              </Form.Item>
            </Flex>

            <Divider />
            <Title level={ 5 }>{ t('data-hub-php-adapter.endpoint') }</Title>
            <Form.Item label={ t('data-hub-php-adapter.url') }>
              <Text copyable>{ endpointUrl }</Text>
            </Form.Item>
            <Form.Item label={ t('data-hub-php-adapter.anonymous') } name="allowAnonymous" valuePropName="checked">
              <Switch />
            </Form.Item>
            { !allowAnonymous && (
              <Form.Item
                label={ t('data-hub-php-adapter.api-keys') }
                name="apiKeys"
                extra={ t('data-hub-php-adapter.api-keys-help') }
              >
                <TextArea autoSize={ { minRows: 2, maxRows: 6 } } />
              </Form.Item>
            ) }
          </Flex>
        </Form>

        <Flex justify="space-between">
          <Button danger loading={ deleting } onClick={ remove }>{ t('data-hub-php-adapter.delete') }</Button>
          <Flex gap={ 8 }>
            <Button onClick={ () => { form.setFieldsValue(toFormValues(configuration)); markDirty(false) } }>
              { t('data-hub-php-adapter.reset') }
            </Button>
            <Button type="primary" loading={ saving } onClick={ () => { void save() } }>
              { t('data-hub-php-adapter.save') }
            </Button>
          </Flex>
        </Flex>

        <Divider />
        <PhpExportRuns configName={ configName } />
      </Flex>
    </Content>
  )
}
