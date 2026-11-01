import { container, type IAbstractPlugin } from '@pimcore/studio-ui-bundle'
import { DynamicTypeDataHubPhpAdapter } from './dynamic-type'

const ADAPTER_REGISTRY_ID = 'DataHub/DynamicTypes/Adapter/Registry'

interface AdapterRegistry {
  registerDynamicType: (type: DynamicTypeDataHubPhpAdapter) => void
}

export const DataHubPhpAdapterPlugin: IAbstractPlugin = {
  name: 'data-hub-php-adapter-plugin',
  onStartup (): void {
    if (!container.isBound(ADAPTER_REGISTRY_ID)) {
      return
    }

    container.get<AdapterRegistry>(ADAPTER_REGISTRY_ID).registerDynamicType(new DynamicTypeDataHubPhpAdapter())
  }
}
