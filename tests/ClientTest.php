<?php

declare(strict_types=1);

namespace MagDV\MtForwarderRegistry\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MagDV\MtForwarderRegistry\Api\RegistryApi;
use MagDV\MtForwarderRegistry\Api\SystemApi;
use MagDV\MtForwarderRegistry\ApiException;
use MagDV\MtForwarderRegistry\Configuration;
use MagDV\MtForwarderRegistry\Model\Error;
use MagDV\MtForwarderRegistry\Model\Forwarder;
use MagDV\MtForwarderRegistry\Model\ForwarderList;
use MagDV\MtForwarderRegistry\Model\Health;
use MagDV\MtForwarderRegistry\Model\Meta;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    private function client(MockHandler $mock): Client
    {
        $this->history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    private function config(): Configuration
    {
        return Configuration::getDefaultConfiguration()
            ->setHost('https://forwarder-registry.example.test');
    }

    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function sampleForwarder(string $registryNumber = 'GL-B044-00112-00/00000051'): array
    {
        return [
            'registry_number' => $registryNumber,
            'included_at' => '2024-01-15',
            'entity_type' => 'ul',
            'inn' => '7707083893',
            'ogrn' => '1027700132195',
            'full_name' => 'ООО Пример',
            'address' => 'Москва',
            'deleted' => false,
            'updated_at' => '2024-06-01T12:00:00Z',
            'changed_in_version' => 42,
        ];
    }

    private function lastRequestPath(): string
    {
        self::assertNotEmpty($this->history);
        $request = $this->history[array_key_last($this->history)]['request'];

        return $request->getUri()->getPath();
    }

    public function testDefaultTimeouts(): void
    {
        $config = new Configuration();

        self::assertSame(1.0, $config->getTimeout());
        self::assertSame(0.5, $config->getConnectTimeout());
    }

    public function testCustomTimeoutsAreSentOnRequest(): void
    {
        $mock = new MockHandler([
            $this->json(200, ['status' => 'ok', 'ready' => true]),
        ]);
        $config = (new Configuration())
            ->setHost('https://forwarder-registry.example.test')
            ->setTimeout(3.0)
            ->setConnectTimeout(1.5);
        $api = new SystemApi($this->client($mock), $config);

        $api->getHealth();

        self::assertNotEmpty($this->history);
        $options = $this->history[0]['options'];
        self::assertSame(3.0, $options['timeout']);
        self::assertSame(1.5, $options['connect_timeout']);
    }

    public function testDefaultTimeoutsAreSentOnRequest(): void
    {
        $mock = new MockHandler([
            $this->json(200, ['status' => 'ok', 'ready' => true]),
        ]);
        $api = new SystemApi($this->client($mock), $this->config());

        $api->getHealth();

        $options = $this->history[0]['options'];
        self::assertSame(1.0, $options['timeout']);
        self::assertSame(0.5, $options['connect_timeout']);
    }

    public function testGetHealth(): void
    {
        $mock = new MockHandler([
            $this->json(200, ['status' => 'ok', 'ready' => true]),
        ]);
        $api = new SystemApi($this->client($mock), $this->config());

        $health = $api->getHealth();

        self::assertInstanceOf(Health::class, $health);
        self::assertSame('ok', $health->getStatus());
        self::assertTrue($health->getReady());
        self::assertSame('/health', $this->lastRequestPath());
    }

    public function testGetReady(): void
    {
        $mock = new MockHandler([
            $this->json(200, ['status' => 'ok', 'ready' => true]),
        ]);
        $api = new SystemApi($this->client($mock), $this->config());

        $health = $api->getReady();

        self::assertInstanceOf(Health::class, $health);
        self::assertTrue($health->getReady());
        self::assertSame('/ready', $this->lastRequestPath());
    }

    public function testGetReadyNotReadyThrows503(): void
    {
        $mock = new MockHandler([
            $this->json(503, ['status' => 'not_ready', 'ready' => false]),
        ]);
        $api = new SystemApi($this->client($mock), $this->config());

        try {
            $api->getReady();
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(503, $e->getCode());
            $obj = $e->getResponseObject();
            self::assertInstanceOf(Health::class, $obj);
            self::assertFalse($obj->getReady());
        }
    }

    public function testGetMeta(): void
    {
        $mock = new MockHandler([
            $this->json(200, [
                'source_page_url' => 'https://sicmt.ru/reestr',
                'source_file_url' => 'https://sicmt.ru/file.xlsx',
                'file_name' => 'reestr.xlsx',
                'synced_at' => '2024-06-01T12:00:00Z',
                'current_version' => 7,
                'record_count' => 100,
                'ready' => true,
            ]),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        $meta = $api->getMeta();

        self::assertInstanceOf(Meta::class, $meta);
        self::assertSame(7, $meta->getCurrentVersion());
        self::assertSame(100, $meta->getRecordCount());
        self::assertTrue($meta->getReady());
        self::assertSame('/v1/meta', $this->lastRequestPath());
    }

    public function testListForwarders(): void
    {
        $item = $this->sampleForwarder();
        $mock = new MockHandler([
            $this->json(200, [
                'total' => 1,
                'limit' => 50,
                'offset' => 0,
                'items' => [$item],
            ]),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        $list = $api->listForwarders(inn: '7707083893', deleted: 'false', limit: 50);

        self::assertInstanceOf(ForwarderList::class, $list);
        self::assertSame(1, $list->getTotal());
        self::assertCount(1, $list->getItems());
        self::assertSame('7707083893', $list->getItems()[0]->getInn());

        $query = $this->history[0]['request']->getUri()->getQuery();
        self::assertStringContainsString('inn=7707083893', $query);
        self::assertSame('/v1/forwarders', $this->lastRequestPath());
    }

    public function testGetForwardersByINN(): void
    {
        $mock = new MockHandler([
            $this->json(200, [
                'total' => 1,
                'limit' => 0,
                'offset' => 0,
                'items' => [$this->sampleForwarder()],
            ]),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        $list = $api->getForwardersByINN('7707083893');

        self::assertInstanceOf(ForwarderList::class, $list);
        self::assertSame('/v1/forwarders/by-inn/7707083893', $this->lastRequestPath());
    }

    public function testGetForwarderByRegistryNumberWithSlash(): void
    {
        $number = 'GL-B044-00112-00/00000051';
        $mock = new MockHandler([
            $this->json(200, $this->sampleForwarder($number)),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        $forwarder = $api->getForwarderByRegistryNumber($number);

        self::assertInstanceOf(Forwarder::class, $forwarder);
        self::assertSame($number, $forwarder->getRegistryNumber());
        self::assertSame('/v1/forwarders/GL-B044-00112-00%2F00000051', $this->lastRequestPath());
    }

    public function testGetForwarderNotFoundThrows404WithErrorBody(): void
    {
        $mock = new MockHandler([
            $this->json(404, ['error' => 'not found']),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        try {
            $api->getForwarderByRegistryNumber('MISSING');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
            $obj = $e->getResponseObject();
            self::assertInstanceOf(Error::class, $obj);
            self::assertSame('not found', $obj->getError());
        }
    }

    public function testListForwardersBadRequestThrows400WithErrorBody(): void
    {
        $mock = new MockHandler([
            $this->json(400, ['error' => 'invalid query']),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        try {
            $api->listForwarders(deleted: 'nope');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
            $obj = $e->getResponseObject();
            self::assertInstanceOf(Error::class, $obj);
            self::assertSame('invalid query', $obj->getError());
        }
    }

    public function testListForwardersUnavailableThrows503WithErrorBody(): void
    {
        $mock = new MockHandler([
            $this->json(503, ['error' => 'registry not ready']),
        ]);
        $api = new RegistryApi($this->client($mock), $this->config());

        try {
            $api->listForwarders();
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(503, $e->getCode());
            $obj = $e->getResponseObject();
            self::assertInstanceOf(Error::class, $obj);
            self::assertSame('registry not ready', $obj->getError());
        }
    }
}
