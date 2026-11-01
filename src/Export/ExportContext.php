<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export;

use Closure;
use Generator;
use Pimcore\Model\DataObject\Concrete;
use Psr\Container\ContainerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Available as $context inside the stored export code.
 */
final class ExportContext
{
    private const int MAX_LOG_LINES = 1000;

    /**
     * @var list<string>
     */
    private array $logs = [];

    /**
     * @var array<string, HttpClientInterface>
     */
    private array $clients = [];

    /**
     * @param array<string, mixed> $parameters Query/body parameters of an HTTP call, empty otherwise
     * @param (Closure(string): HttpClientInterface)|null $clientResolver
     * @param (Closure(): iterable<Concrete>)|null $objectResolver
     */
    public function __construct(
        public readonly string $name,
        public readonly string $trigger,
        public readonly array $parameters,
        private readonly ContainerInterface $container,
        private readonly ?Closure $clientResolver = null,
        private readonly ?Closure $objectResolver = null,
    ) {
    }

    public function parameter(string $name, mixed $default = null): mixed
    {
        return $this->parameters[$name] ?? $default;
    }

    /**
     * Fetches a public service from the container, e.g. $context->get('doctrine.dbal.default_connection').
     */
    public function get(string $id): mixed
    {
        return $this->container->get($id);
    }

    /**
     * An authenticated HTTP client for a configured API client, e.g. $context->client('shop')->request('GET', 'api/products').
     * Relative URLs are resolved against the client's base URL.
     */
    public function client(string $name): HttpClientInterface
    {
        if ($this->clientResolver === null) {
            throw new \LogicException('API clients are not available in this context.');
        }

        return $this->clients[$name] ??= ($this->clientResolver)($name);
    }

    /**
     * The data objects selected in the export configuration (rules and manually picked objects).
     *
     * @return Generator<int, Concrete>
     */
    public function objects(): Generator
    {
        if ($this->objectResolver === null) {
            return;
        }

        yield from ($this->objectResolver)();
    }

    public function log(string $message): void
    {
        if (count($this->logs) < self::MAX_LOG_LINES) {
            $this->logs[] = sprintf('[%s] %s', date('H:i:s'), $message);
        } elseif (count($this->logs) === self::MAX_LOG_LINES) {
            $this->logs[] = sprintf('… log truncated after %d lines', self::MAX_LOG_LINES);
        }
    }

    /**
     * @return list<string>
     */
    public function logs(): array
    {
        return $this->logs;
    }
}
