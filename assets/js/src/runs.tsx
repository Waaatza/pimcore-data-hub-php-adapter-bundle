import React from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import {
  Alert,
  Button,
  Collapse,
  Flex,
  FormattedDateTime,
  Tag,
  Text,
  Title
} from '@pimcore/studio-ui-bundle/components'
import { type PhpExportRun, type RunStatus, runFileUrl, useGetPhpExportRunsQuery } from './api'

const statusColor: Record<RunStatus, string> = {
  queued: 'default',
  running: 'processing',
  succeeded: 'success',
  failed: 'error'
}

const formatBytes = (bytes: number): string => {
  if (bytes < 1024) {
    return `${bytes} B`
  }

  return bytes < 1024 * 1024 ? `${(bytes / 1024).toFixed(1)} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

const duration = (run: PhpExportRun): string | null => {
  if (run.startedAt === null || run.finishedAt === null) {
    return null
  }

  const seconds = run.finishedAt - run.startedAt

  return seconds < 60 ? `${seconds} s` : `${Math.floor(seconds / 60)} min ${seconds % 60} s`
}

const isActive = (run: PhpExportRun): boolean => run.status === 'queued' || run.status === 'running'

export const PhpExportRuns = ({ configName }: { configName: string }): React.JSX.Element => {
  const { t } = useTranslation()
  const [polling, setPolling] = React.useState(false)
  const { data, refetch } = useGetPhpExportRunsQuery(configName, { pollingInterval: polling ? 2000 : 0 })
  const runs = data?.items ?? []
  const hasActiveRun = runs.some(isActive)

  React.useEffect(() => {
    setPolling(hasActiveRun)
  }, [hasActiveRun])

  return (
    <Flex vertical gap={ 8 }>
      <Flex align="center" justify="space-between">
        <Title level={ 5 }>{ t('data-hub-php-adapter.runs') }</Title>
        <Button size="small" onClick={ () => { void refetch() } }>{ t('data-hub-php-adapter.runs-refresh') }</Button>
      </Flex>

      { runs.length === 0 && <Text type="secondary">{ t('data-hub-php-adapter.runs-empty') }</Text> }

      { runs.map(run => {
        return (
          <Flex key={ run.id } vertical gap={ 4 }>
            <Flex align="center" gap={ 8 } wrap="wrap">
              <Tag color={ statusColor[run.status] }>{ t(`data-hub-php-adapter.status.${run.status}`) }</Tag>
              <Text>#{ run.id }</Text>
              <Text type="secondary"><FormattedDateTime timestamp={ run.createdAt } timeStyle="medium" /></Text>
              <Text type="secondary">
                { t(`data-hub-php-adapter.trigger.${run.trigger}`) }{ run.user !== null ? ` · ${run.user}` : '' }
              </Text>
              { duration(run) !== null && <Text type="secondary">{ duration(run) }</Text> }
              { run.rowCount !== null && <Text type="secondary">{ t('data-hub-php-adapter.rows', { count: run.rowCount }) }</Text> }
              { run.hasFile && (
                <Button href={ runFileUrl(run.id) } size="small" type="link">
                  { t('data-hub-php-adapter.download') }{ run.fileSize !== null ? ` (${formatBytes(run.fileSize)})` : '' }
                </Button>
              ) }
            </Flex>
            { run.status === 'failed' && run.error !== null && (
              <Alert showIcon type="error" message={ run.error } />
            ) }
            { run.log !== null && run.log !== '' && (
              <Collapse
                size="small"
                items={ [{
                  key: 'log',
                  label: t('data-hub-php-adapter.log'),
                  children: <pre style={ { margin: 0, whiteSpace: 'pre-wrap' } }>{ run.log }</pre>
                }] }
              />
            ) }
          </Flex>
        )
      }) }
    </Flex>
  )
}
