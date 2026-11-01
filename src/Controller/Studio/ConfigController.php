<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Controller\Studio;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Watza\DataHubPhpAdapterBundle\Export\CodeCompiler;
use Watza\DataHubPhpAdapterBundle\Export\ExportSettings;
use Watza\DataHubPhpAdapterBundle\Export\ObjectSelection;
use Watza\DataHubPhpAdapterBundle\Export\ObjectSelectionResolver;
use Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle;
use Watza\DataHubPhpAdapterBundle\Run\ExportFiles;
use Watza\DataHubPhpAdapterBundle\Run\RunPresenter;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;

/**
 * @internal
 */
final readonly class ConfigController
{
    public function __construct(
        private SecurityServiceInterface $securityService,
        private CodeCompiler $compiler,
        private RunRepository $runs,
        private RunPresenter $presenter,
        private ExportFiles $files,
        private LoggerInterface $logger,
        private ObjectSelectionResolver $objectResolver,
    ) {
    }

    #[Route(path: '/config/{name}', name: 'data_hub_php_adapter_config_get', methods: ['GET'])]
    public function get(string $name): JsonResponse
    {
        $user = $this->checkPermission();

        return $this->respond($this->fetch($name), $user);
    }

    #[Route(path: '/config/{name}', name: 'data_hub_php_adapter_config_update', methods: ['PUT'])]
    public function update(string $name, Request $request): JsonResponse
    {
        $user = $this->checkPermission();
        $configuration = $this->fetch($name);

        if (!$configuration->isAllowed('update')) {
            throw new AccessDeniedHttpException('Permission denied for this Data Hub configuration.');
        }

        $payload = $this->payload($request);
        $current = $this->normalize($configuration);
        $savedModificationDate = (int) ($current['general']['modificationDate'] ?? 0);
        $clientModificationDate = (int) ($payload['general']['modificationDate'] ?? 0);

        if ($clientModificationDate < $savedModificationDate) {
            throw new ConflictHttpException('The configuration was modified in the meantime. Reload and try again.');
        }

        $general = $current['general'];
        $general['active'] = (bool) ($payload['general']['active'] ?? $general['active']);
        $general['description'] = (string) ($payload['general']['description'] ?? $general['description']);
        $general['group'] = (string) ($payload['general']['group'] ?? $general['group']);
        $general['modificationDate'] = time();

        $security = $this->security($payload['security'] ?? $current['security'], $general['active']);
        $settings = $this->settings(
            ExportSettings::fromConfiguration($current),
            is_array($payload[PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE] ?? null) ? $payload[PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE] : [],
            $user,
            $name
        );

        unset($current['name']);

        $configuration->setConfiguration([
            ...$current,
            'general' => $general,
            'security' => $security,
            PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE => $settings->toArray(),
        ]);
        $configuration->save();

        return $this->respond($configuration, $user);
    }

    #[Route(path: '/config/{name}', name: 'data_hub_php_adapter_config_delete', methods: ['DELETE'])]
    public function delete(string $name): Response
    {
        $this->checkPermission();
        $configuration = $this->fetch($name);

        if (!$configuration->isAllowed('delete')) {
            throw new AccessDeniedHttpException('Permission denied for this Data Hub configuration.');
        }

        $configuration->delete();
        $this->files->delete($this->runs->deleteForConfiguration($name));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/config/{name}/runs', name: 'data_hub_php_adapter_runs_list', methods: ['GET'])]
    public function runs(string $name): JsonResponse
    {
        $this->checkPermission();
        $this->fetch($name);

        return new JsonResponse(['items' => array_map($this->presenter->present(...), $this->runs->latest($name))]);
    }

    #[Route(path: '/config/{name}/runs', name: 'data_hub_php_adapter_runs_create', methods: ['POST'])]
    public function start(string $name): JsonResponse
    {
        $user = $this->checkPermission();
        $settings = ExportSettings::fromConfiguration($this->normalize($this->fetch($name)));

        if (trim($settings->code) === '') {
            throw new BadRequestHttpException('No export code configured. Save the code first.');
        }

        if ($this->runs->hasActive($name)) {
            throw new ConflictHttpException('An export of this configuration is already queued or running.');
        }

        $id = $this->runs->create($name, RunRepository::TRIGGER_MANUAL, $user->getId());

        return new JsonResponse($this->presenter->present($this->runs->get($id) ?? []), Response::HTTP_CREATED);
    }

    #[Route(path: '/config/{name}/objects/preview', name: 'data_hub_php_adapter_objects_preview', methods: ['POST'])]
    public function previewObjects(string $name, Request $request): JsonResponse
    {
        $user = $this->checkPermission();
        $saved = ExportSettings::fromConfiguration($this->normalize($this->fetch($name)))->objects;
        $selection = ObjectSelection::fromArray($this->payload($request)['objects'] ?? []);

        // Non-administrators preview with the saved condition, never with a submitted one
        if (!$user->isAdmin()) {
            $selection = $selection->withCondition($saved->condition);
        }

        try {
            return new JsonResponse($this->objectResolver->preview($selection));
        } catch (\Throwable $exception) {
            throw new BadRequestHttpException('Invalid object selection: ' . $exception->getMessage(), $exception);
        }
    }

    #[Route(path: '/classes', name: 'data_hub_php_adapter_classes', methods: ['GET'])]
    public function classes(): JsonResponse
    {
        $this->checkPermission();
        $items = [];

        foreach ((new ClassDefinition\Listing())->load() as $class) {
            $items[] = ['id' => (string) $class->getId(), 'name' => (string) $class->getName()];
        }

        usort($items, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return new JsonResponse(['items' => $items]);
    }

    #[Route(path: '/runs/{id}/file', name: 'data_hub_php_adapter_runs_file', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function file(int $id): BinaryFileResponse
    {
        $this->checkPermission();
        $run = $this->runs->get($id);

        if ($run === null || $run['file_name'] === null || $run['status'] !== RunRepository::STATUS_SUCCEEDED) {
            throw new NotFoundHttpException('Export file not found.');
        }

        $this->fetch((string) $run['configuration']);
        $path = $this->files->path((string) $run['file_name']);

        if (!is_file($path)) {
            throw new NotFoundHttpException('Export file not found.');
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $this->files->downloadName((string) $run['configuration'], (int) $run['created_at'], (string) $run['file_name'])
        );

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function settings(ExportSettings $current, array $payload, UserInterface $user, string $name): ExportSettings
    {
        $code = array_key_exists('code', $payload) ? (string) $payload['code'] : $current->code;
        $codeChanged = $code !== $current->code;

        if ($codeChanged && !$user->isAdmin()) {
            throw new AccessDeniedHttpException('Only administrators may change the export code.');
        }

        if (strlen($code) > ExportSettings::MAX_CODE_LENGTH) {
            throw new BadRequestHttpException('The export code is too long.');
        }

        if ($codeChanged && trim($code) !== '' && ($error = $this->compiler->lint($code)) !== null) {
            throw new BadRequestHttpException('Syntax error in export code: ' . $error);
        }

        $format = (string) ($payload['format'] ?? $current->format);
        if (!in_array($format, ExportSettings::FORMATS, true)) {
            throw new BadRequestHttpException(sprintf('Unsupported format "%s".', $format));
        }

        $delimiter = (string) ($payload['csvDelimiter'] ?? $current->csvDelimiter);
        if (!in_array($delimiter, ExportSettings::CSV_DELIMITERS, true)) {
            throw new BadRequestHttpException('Unsupported CSV delimiter.');
        }

        $schedule = trim((string) ($payload['schedule'] ?? $current->schedule));
        if (!ExportSettings::isValidSchedule($schedule)) {
            throw new BadRequestHttpException(sprintf('Invalid cron expression "%s".', $schedule));
        }

        $objects = array_key_exists('objects', $payload) ? ObjectSelection::fromArray($payload['objects']) : $current->objects;

        // The SQL condition is executed like code, so only administrators may change it
        if ($objects->condition !== $current->objects->condition && !$user->isAdmin()) {
            throw new AccessDeniedHttpException('Only administrators may change the object condition.');
        }

        if ($objects->condition !== $current->objects->condition && $objects->condition !== '') {
            $this->validateSelection($objects);
        }

        if ($codeChanged) {
            $this->logger->notice('Data Hub PHP export code changed', [
                'configuration' => $name,
                'user' => $user->getName(),
                'previousHash' => hash('sha256', $current->code),
                'newHash' => hash('sha256', $code),
            ]);
        }

        return new ExportSettings(
            code: $code,
            format: $format,
            csvDelimiter: $delimiter,
            schedule: $schedule,
            scheduleUpdatedAt: $schedule !== $current->schedule ? time() : $current->scheduleUpdatedAt,
            codeModifiedBy: $codeChanged ? $user->getName() : $current->codeModifiedBy,
            codeModifiedAt: $codeChanged ? time() : $current->codeModifiedAt,
            objects: $objects,
        );
    }

    private function validateSelection(ObjectSelection $selection): void
    {
        try {
            $this->objectResolver->preview($selection, 0);
        } catch (\Throwable $exception) {
            throw new BadRequestHttpException('Invalid object selection: ' . $exception->getMessage(), $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function security(mixed $security, bool $active): array
    {
        if (!is_array($security)) {
            throw new BadRequestHttpException('Invalid security configuration.');
        }

        $method = $security['method'] ?? Configuration::SECURITYCONFIG_AUTH_APIKEY;

        if ($method === 'none') {
            return ['method' => 'none'];
        }

        if ($method !== Configuration::SECURITYCONFIG_AUTH_APIKEY) {
            throw new BadRequestHttpException('Unsupported security method.');
        }

        $apiKeys = $security['apikey'] ?? [];
        $apiKeys = is_array($apiKeys) ? $apiKeys : [$apiKeys];
        $apiKeys = array_values(array_filter(array_map('trim', array_map('strval', $apiKeys))));

        if ($active && $apiKeys === []) {
            throw new BadRequestHttpException('An active endpoint requires at least one API key.');
        }

        return ['method' => $method, 'apikey' => $apiKeys];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException('Invalid request body.', $exception);
        }

        if (!is_array($payload)) {
            throw new BadRequestHttpException('Invalid request body.');
        }

        return $payload;
    }

    private function respond(Configuration $configuration, UserInterface $user): JsonResponse
    {
        return new JsonResponse([
            'configuration' => $this->normalize($configuration),
            'modificationDate' => $configuration->getModificationDate(),
            'canEditCode' => $user->isAdmin(),
        ]);
    }

    /**
     * A configuration created through the generic Data Hub "add" action only contains the general
     * section (type, name, dates), permissions and workspaces. Fill in every section the editor uses.
     *
     * @return array<string, mixed>
     */
    private function normalize(Configuration $configuration): array
    {
        $data = $configuration->getConfiguration();

        $general = is_array($data['general'] ?? null) ? $data['general'] : [];
        $general += ['active' => false, 'description' => '', 'group' => ''];

        $security = is_array($data['security'] ?? null) ? $data['security'] : [];
        $security += ['method' => Configuration::SECURITYCONFIG_AUTH_APIKEY, 'apikey' => []];

        return [
            ...$data,
            'name' => $configuration->getName(),
            'general' => $general,
            'security' => $security,
            'permissions' => $data['permissions'] ?? ['user' => [], 'role' => []],
            'workspaces' => $data['workspaces'] ?? [],
            PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE => ExportSettings::fromConfiguration($data)->toArray(),
        ];
    }

    private function fetch(string $name): Configuration
    {
        $configuration = Configuration::getByName($name);

        if (
            !$configuration instanceof Configuration
            || $configuration->getType() !== PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE
        ) {
            throw new NotFoundHttpException(sprintf('PHP Data Hub configuration "%s" not found.', $name));
        }

        return $configuration;
    }

    private function checkPermission(): UserInterface
    {
        $user = $this->securityService->getCurrentUser();

        if (
            !$user->isAllowed('plugin_datahub_config')
            || (!$user->isAllowed('plugin_datahub_admin') && !$user->isAllowed(PimcoreDataHubPhpAdapterBundle::ADAPTER_PERMISSION))
        ) {
            throw new AccessDeniedHttpException('Permission denied for the PHP Data Hub adapter.');
        }

        return $user;
    }
}
