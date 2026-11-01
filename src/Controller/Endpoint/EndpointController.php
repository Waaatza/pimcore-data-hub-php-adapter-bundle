<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Controller\Endpoint;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Watza\DataHubPhpAdapterBundle\Export\ExportSettings;
use Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle;
use Watza\DataHubPhpAdapterBundle\Run\ExportFiles;
use Watza\DataHubPhpAdapterBundle\Run\ExportProcessRunner;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;

/**
 * Runs the export of an active php configuration and returns the generated file.
 *
 * Query parameters and a JSON body are passed to the export code as $context->parameters.
 */
final readonly class EndpointController
{
    public function __construct(
        private RunRepository $runs,
        private ExportProcessRunner $processRunner,
        private ExportFiles $files,
        #[Autowire('%data_hub_php_adapter.http_timeout%')]
        private int $timeout,
    ) {
    }

    #[Route(
        '/datahub/php/{name}',
        name: 'data_hub_php_adapter_endpoint',
        requirements: ['name' => '[A-Za-z0-9_-]+'],
        methods: ['GET', 'POST']
    )]
    public function __invoke(string $name, Request $request): Response
    {
        $configuration = Configuration::getByName($name);

        if (
            !$configuration instanceof Configuration
            || $configuration->getType() !== PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE
            || !$configuration->isActive()
        ) {
            return $this->error('Data Hub endpoint not found.', Response::HTTP_NOT_FOUND);
        }

        if (!$this->isAuthorized($request, $configuration)) {
            return $this->error('Invalid API key.', Response::HTTP_UNAUTHORIZED);
        }

        $settings = ExportSettings::fromConfiguration($configuration->getConfiguration());

        if (trim($settings->code) === '') {
            return $this->error('No export code configured for this endpoint.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $runId = $this->runs->create($name, RunRepository::TRIGGER_HTTP, parameters: $this->parameters($request));

        if (!$this->runs->claim($runId)) {
            return $this->error('The export could not be started.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $run = $this->processRunner->run($runId, $this->timeout);

        // Details of a failed run are only shown in Studio, not to the (external) caller.
        if (($run['status'] ?? null) !== RunRepository::STATUS_SUCCEEDED || ($settings->writesFile() && ($run['file_name'] ?? null) === null)) {
            return $this->error(sprintf('The export failed (run %d).', $runId), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        if (!$settings->writesFile()) {
            return new JsonResponse(['run' => $runId, 'rows' => (int) ($run['row_count'] ?? 0)]);
        }

        $response = new BinaryFileResponse($this->files->path((string) $run['file_name']));
        $response->headers->set('Content-Type', $settings->contentType());
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $this->files->downloadName($name, (int) $run['created_at'], (string) $run['file_name'])
        );

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function parameters(Request $request): array
    {
        $parameters = $request->query->all();
        unset($parameters['apikey']);

        $content = $request->getContent();
        if ($content !== '') {
            try {
                $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($body)) {
                    $parameters = [...$parameters, ...$body];
                }
            } catch (\JsonException) {
            }
        }

        return $parameters;
    }

    private function isAuthorized(Request $request, Configuration $configuration): bool
    {
        $securityConfig = $configuration->getSecurityConfig();
        $method = $securityConfig['method'] ?? null;

        if ($method === 'none') {
            return true;
        }

        if ($method !== Configuration::SECURITYCONFIG_AUTH_APIKEY) {
            return false;
        }

        $apiKey = $request->headers->get('apikey')
            ?? $request->headers->get('X-API-Key')
            ?? $request->query->getString('apikey');

        if ($apiKey === '') {
            return false;
        }

        $configuredKeys = $securityConfig['apikey'] ?? [];
        $configuredKeys = is_array($configuredKeys) ? $configuredKeys : [$configuredKeys];

        foreach ($configuredKeys as $configuredKey) {
            if (is_string($configuredKey) && hash_equals($configuredKey, $apiKey)) {
                return true;
            }
        }

        return false;
    }

    private function error(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status);
    }
}
