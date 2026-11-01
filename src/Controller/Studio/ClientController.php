<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Controller\Studio;

use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientConfig;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientFactory;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientRepository;
use Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle;

/**
 * API clients for external systems. Everyone with access to the adapter may list them (without
 * secrets); creating, changing, deleting and testing is restricted to administrators.
 *
 * @internal
 */
final readonly class ClientController
{
    public function __construct(
        private SecurityServiceInterface $securityService,
        private ApiClientRepository $clients,
        private ApiClientFactory $factory,
    ) {
    }

    #[Route(path: '/clients', name: 'data_hub_php_adapter_clients_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $user = $this->user();

        return new JsonResponse(['items' => $this->clients->listForUi(), 'canEdit' => $user->isAdmin()]);
    }

    #[Route(path: '/clients/{name}', name: 'data_hub_php_adapter_clients_save', methods: ['PUT'])]
    public function save(string $name, Request $request): JsonResponse
    {
        $user = $this->admin();

        if (!ApiClientConfig::isValidName($name)) {
            throw new BadRequestHttpException('The name may only contain lower-case letters, digits, "-" and "_" (max. 64 characters).');
        }

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new BadRequestHttpException('Invalid request body.', $exception);
        }

        $client = $this->build($name, is_array($payload) ? $payload : [], $this->clients->find($name));
        $this->clients->save($client, (string) $user->getName());

        return $this->list();
    }

    #[Route(path: '/clients/{name}', name: 'data_hub_php_adapter_clients_delete', methods: ['DELETE'])]
    public function delete(string $name): Response
    {
        $this->admin();

        if (!$this->clients->delete($name)) {
            throw new NotFoundHttpException(sprintf('API client "%s" not found.', $name));
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/clients/{name}/test', name: 'data_hub_php_adapter_clients_test', methods: ['POST'])]
    public function test(string $name): JsonResponse
    {
        $this->admin();
        $client = $this->clients->find($name) ?? throw new NotFoundHttpException(sprintf('API client "%s" not found.', $name));

        if ($client->authType === ApiClientConfig::AUTH_OAUTH2) {
            try {
                // Always fetch a fresh token, so the test proves the credentials work
                $this->factory->oauthToken($client, refresh: true);
            } catch (\Throwable $exception) {
                return new JsonResponse(['success' => false, 'status' => null, 'durationMs' => 0, 'message' => $exception->getMessage()]);
            }
        }

        return new JsonResponse($this->factory->test($client));
    }

    /**
     * Secrets that are left empty keep their stored value, so the UI never has to know them.
     *
     * @param array<string, mixed> $payload
     */
    private function build(string $name, array $payload, ?ApiClientConfig $existing): ApiClientConfig
    {
        $strings = static function (mixed $value): array {
            $result = [];
            foreach (is_array($value) ? $value : [] as $key => $item) {
                $key = trim((string) $key);
                if ($key !== '' && is_scalar($item)) {
                    $result[$key] = trim((string) $item);
                }
            }

            return $result;
        };

        $authType = (string) ($payload['authType'] ?? ApiClientConfig::AUTH_NONE);
        if (!in_array($authType, ApiClientConfig::AUTH_TYPES, true)) {
            throw new BadRequestHttpException(sprintf('Unsupported authentication "%s".', $authType));
        }

        $baseUrl = trim((string) ($payload['baseUrl'] ?? ''));
        if (!ApiClientConfig::isValidUrl($baseUrl)) {
            throw new BadRequestHttpException('The base URL must be an absolute http(s) URL without credentials.');
        }

        $headers = $strings($payload['headers'] ?? []);
        foreach (array_keys($headers) as $header) {
            if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $header)) {
                throw new BadRequestHttpException(sprintf('Invalid header name "%s".', $header));
            }
        }

        $credentials = [];
        $submitted = $strings($payload['credentials'] ?? []);
        $keepStored = $existing !== null && $existing->authType === $authType;

        foreach (ApiClientConfig::CREDENTIAL_FIELDS[$authType] as $field) {
            $value = $submitted[$field] ?? '';
            $credentials[$field] = $value !== '' ? $value : ($keepStored ? $existing->credential($field) : '');

            if ($credentials[$field] === '') {
                throw new BadRequestHttpException(sprintf('The credential "%s" is required for this authentication.', $field));
            }
        }

        $options = $strings($payload['options'] ?? []);
        $required = match ($authType) {
            ApiClientConfig::AUTH_BASIC => ['username'],
            ApiClientConfig::AUTH_OAUTH2 => ['tokenUrl', 'clientId'],
            default => [],
        };
        foreach ($required as $option) {
            if (($options[$option] ?? '') === '') {
                throw new BadRequestHttpException(sprintf('The option "%s" is required for this authentication.', $option));
            }
        }

        $timeout = (float) ($payload['timeout'] ?? 30);

        return new ApiClientConfig(
            name: $name,
            label: trim((string) ($payload['label'] ?? '')) ?: $name,
            baseUrl: $baseUrl,
            authType: $authType,
            options: $options,
            headers: $headers,
            credentials: $credentials,
            timeout: max(1.0, min(600.0, $timeout)),
            testPath: trim((string) ($payload['testPath'] ?? '')),
        );
    }

    private function user(): UserInterface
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

    private function admin(): UserInterface
    {
        $user = $this->user();

        if (!$user->isAdmin()) {
            throw new AccessDeniedHttpException('Only administrators may manage API clients.');
        }

        return $user;
    }
}
