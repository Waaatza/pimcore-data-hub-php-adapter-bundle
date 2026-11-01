import React from 'react'
import type { ElementIcon } from '@pimcore/studio-ui-bundle/modules/widget-manager'
import { PhpAdapterDetailView, type DataHubAdapterDetailViewProps } from './detail-view'

export class DynamicTypeDataHubPhpAdapter {
  readonly id = 'php'

  getIcon (): ElementIcon {
    return { type: 'name', value: 'datahub' }
  }

  getNameTranslationKey (): string {
    return 'data-hub.adapter.php'
  }

  renderDetailView (props: DataHubAdapterDetailViewProps): React.JSX.Element {
    return <PhpAdapterDetailView { ...props } />
  }

  async afterImport (): Promise<void> {}
}
