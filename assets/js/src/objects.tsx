import React, { useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Alert, Button, Flex, Form, Input, Select, Switch, Text, Title } from '@pimcore/studio-ui-bundle/components'
import { ManyToManyRelation, type ManyToManyRelationValue } from '@pimcore/studio-ui-bundle/modules/element'
import {
  type ElementReference,
  type ObjectPreview,
  type ObjectSelection,
  useGetDataObjectClassesQuery,
  usePreviewPhpExportObjectsMutation
} from './api'

// Form values of the relation fields use the Studio relation value shape
export interface ObjectSelectionFormValues {
  classIds: string[]
  folders: ManyToManyRelationValue
  includeSubfolders: boolean
  onlyPublished: boolean
  condition: string
  objects: ManyToManyRelationValue
}

const toRelation = (items: ElementReference[] | undefined, subtype: string | null): ManyToManyRelationValue =>
  (items ?? []).map(item => ({ id: item.id, type: 'object', subtype, fullPath: item.path, isPublished: null }))

const fromRelation = (value: ManyToManyRelationValue | null | undefined): ElementReference[] =>
  (value ?? []).map(item => ({ id: item.id, path: item.fullPath }))

export const toObjectFormValues = (selection: ObjectSelection | undefined): ObjectSelectionFormValues => ({
  classIds: selection?.classIds ?? [],
  folders: toRelation(selection?.folders, 'folder'),
  includeSubfolders: selection?.includeSubfolders ?? true,
  onlyPublished: selection?.onlyPublished ?? true,
  condition: selection?.condition ?? '',
  objects: toRelation(selection?.objects, 'object')
})

export const fromObjectFormValues = (values: Partial<ObjectSelectionFormValues> | undefined): ObjectSelection => ({
  classIds: values?.classIds ?? [],
  folders: fromRelation(values?.folders),
  includeSubfolders: values?.includeSubfolders ?? true,
  onlyPublished: values?.onlyPublished ?? true,
  condition: (values?.condition ?? '').trim(),
  objects: fromRelation(values?.objects)
})

// Only the props both Studio 2025.4 and 2026.x support
const relationProps = {
  allowToClearRelation: true,
  maxItems: null,
  pathFormatterClass: null,
  width: null,
  height: 220,
  dataObjectsAllowed: true,
  assetsAllowed: false,
  documentsAllowed: false
}

export const ObjectSelectionSection = ({ configName, canEditCondition }: { configName: string, canEditCondition: boolean }): React.JSX.Element => {
  const { t } = useTranslation()
  const form = Form.useFormInstance()
  const { data: classes } = useGetDataObjectClassesQuery()
  const [previewObjects, { isLoading: previewing }] = usePreviewPhpExportObjectsMutation()
  const [preview, setPreview] = useState<ObjectPreview | null>(null)
  const [previewError, setPreviewError] = useState('')

  const runPreview = async (): Promise<void> => {
    setPreview(null)
    setPreviewError('')

    try {
      const objects = fromObjectFormValues(form.getFieldValue('objectSelection') as Partial<ObjectSelectionFormValues> | undefined)
      setPreview(await previewObjects({ name: configName, objects }).unwrap())
    } catch (error) {
      const message = (error as { data?: { message?: unknown, detail?: unknown } })?.data
      setPreviewError(typeof message?.message === 'string' ? message.message : (typeof message?.detail === 'string' ? message.detail : t('data-hub-php-adapter.objects-preview-error')))
    }
  }

  return (
    <Flex vertical gap={ 8 }>
      <Title level={ 5 }>{ t('data-hub-php-adapter.objects') }</Title>
      <Text type="secondary">{ t('data-hub-php-adapter.objects-help') }</Text>

      <Form.Item label={ t('data-hub-php-adapter.objects-classes') } name={ ['objectSelection', 'classIds'] }>
        <Select
          allowClear
          mode="multiple"
          options={ (classes?.items ?? []).map(item => ({ value: item.id, label: item.name })) }
          placeholder={ t('data-hub-php-adapter.objects-classes-placeholder') }
        />
      </Form.Item>

      <Form.Item label={ t('data-hub-php-adapter.objects-folders') } name={ ['objectSelection', 'folders'] }>
        <ManyToManyRelation { ...relationProps } allowedDataObjectTypes={ ['folder'] } />
      </Form.Item>

      <Flex gap={ 24 } wrap="wrap">
        <Form.Item label={ t('data-hub-php-adapter.objects-subfolders') } name={ ['objectSelection', 'includeSubfolders'] } valuePropName="checked">
          <Switch />
        </Form.Item>
        <Form.Item label={ t('data-hub-php-adapter.objects-published') } name={ ['objectSelection', 'onlyPublished'] } valuePropName="checked">
          <Switch />
        </Form.Item>
      </Flex>

      <Form.Item
        label={ t('data-hub-php-adapter.objects-condition') }
        name={ ['objectSelection', 'condition'] }
        extra={ canEditCondition ? t('data-hub-php-adapter.objects-condition-help') : t('data-hub-php-adapter.objects-condition-readonly') }
      >
        <Input disabled={ !canEditCondition } placeholder="stock > 0" />
      </Form.Item>

      <Form.Item
        label={ t('data-hub-php-adapter.objects-manual') }
        name={ ['objectSelection', 'objects'] }
        extra={ t('data-hub-php-adapter.objects-manual-help') }
      >
        <ManyToManyRelation { ...relationProps } allowedDataObjectTypes={ ['object', 'variant'] } />
      </Form.Item>

      <Flex align="center" gap={ 12 } wrap="wrap">
        <Button loading={ previewing } onClick={ () => { void runPreview() } }>{ t('data-hub-php-adapter.objects-preview') }</Button>
        { preview !== null && <Text>{ t('data-hub-php-adapter.objects-preview-count', { count: preview.count }) }</Text> }
      </Flex>
      { previewError !== '' && <Alert showIcon type="error" message={ previewError } /> }
      { preview !== null && preview.sample.length > 0 && (
        <Text type="secondary">
          { preview.sample.map(item => item.path).join(', ') }{ preview.count > preview.sample.length ? ', …' : '' }
        </Text>
      ) }
    </Flex>
  )
}
