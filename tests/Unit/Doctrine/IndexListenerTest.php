<?php

declare(strict_types=1);

namespace Enabel\Typesense\Tests\Unit\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Enabel\Typesense\ClientInterface;
use Enabel\Typesense\CollectionInterface;
use Enabel\Typesense\Doctrine\IndexListener;
use Enabel\Typesense\Metadata\DocumentMetadata;
use Enabel\Typesense\Metadata\MetadataRegistryInterface;
use Enabel\Typesense\Type\IntType;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Typesense\Exceptions\TypesenseClientError;

final class IndexListenerTest extends TestCase
{
    private ClientInterface&Stub $client;
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->client = $this->createStub(ClientInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    public function testItUpsertsDocumentOnPostPersist(): void
    {
        $entity = new \stdClass();
        $collection = $this->createMock(CollectionInterface::class);

        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('collection')
            ->with(\stdClass::class)
            ->willReturn($collection);

        $collection->expects(self::once())
            ->method('upsert')
            ->with($entity);

        $event = $this->createEvent(PostPersistEventArgs::class, $entity);
        $this->createListener($client)->postPersist($event);
    }

    public function testItUpsertsDocumentOnPostUpdate(): void
    {
        $entity = new \stdClass();
        $collection = $this->createMock(CollectionInterface::class);

        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('collection')
            ->with(\stdClass::class)
            ->willReturn($collection);

        $collection->expects(self::once())
            ->method('upsert')
            ->with($entity);

        $event = $this->createEvent(PostUpdateEventArgs::class, $entity);
        $this->createListener($client)->postUpdate($event);
    }

    public function testItDeletesDocumentOnPreRemove(): void
    {
        $entity = new class {
            public int $id = 42;
        };

        $metadata = new DocumentMetadata(
            collection: 'products',
            className: $entity::class,
            idProperty: 'id',
            idType: new IntType(),
            fields: [],
        );

        $registry = $this->createStub(MetadataRegistryInterface::class);
        $registry->method('get')->willReturn($metadata);

        $collection = $this->createMock(CollectionInterface::class);

        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('collection')
            ->with($entity::class)
            ->willReturn($collection);

        $collection->expects(self::once())
            ->method('delete')
            ->with('42');

        $event = $this->createEvent(PreRemoveEventArgs::class, $entity);
        $this->createListener($client, [$entity::class], registry: $registry)->preRemove($event);
    }

    public function testItSkipsUnregisteredEntity(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('collection');

        $entity = new \stdClass();

        $event = $this->createEvent(PostPersistEventArgs::class, $entity);
        $this->createListener($client, ['App\Entity\Unknown'])->postPersist($event);
    }

    public function testItCatchesTypesenseErrorAndLogsWarning(): void
    {
        $entity = new \stdClass();
        $collection = $this->createStub(CollectionInterface::class);

        $this->client->method('collection')->willReturn($collection);
        $collection->method('upsert')->willThrowException(
            new TypesenseClientError('Connection refused'),
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('Connection refused'));

        $event = $this->createEvent(PostPersistEventArgs::class, $entity);
        $this->createListener($this->client, logger: $logger)->postPersist($event);
    }

    public function testItHandlesTypesenseErrorWithoutLogger(): void
    {
        $listener = new IndexListener(
            $this->client,
            [\stdClass::class],
        );

        $entity = new \stdClass();
        $collection = $this->createStub(CollectionInterface::class);

        $this->client->method('collection')->willReturn($collection);
        $collection->method('upsert')->willThrowException(
            new TypesenseClientError('Connection refused'),
        );

        $event = $this->createEvent(PostPersistEventArgs::class, $entity);
        $listener->postPersist($event);

        self::assertTrue(true);
    }

    public function testItSkipsUntrackedEntityOnPreRemove(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('collection');

        $entity = new \stdClass();

        $event = $this->createEvent(PreRemoveEventArgs::class, $entity);
        $this->createListener($client, ['App\Entity\Unrelated'])->preRemove($event);
    }

    public function testItCatchesTypesenseErrorOnPreRemoveAndLogsWarning(): void
    {
        $entity = new class {
            public int $id = 42;
        };

        $metadata = new DocumentMetadata(
            collection: 'products',
            className: $entity::class,
            idProperty: 'id',
            idType: new IntType(),
            fields: [],
        );

        $registry = $this->createStub(MetadataRegistryInterface::class);
        $registry->method('get')->willReturn($metadata);

        $collection = $this->createStub(CollectionInterface::class);
        $collection->method('delete')->willThrowException(
            new TypesenseClientError('Not found'),
        );

        $this->client->method('collection')->willReturn($collection);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('Not found'));

        $event = $this->createEvent(PreRemoveEventArgs::class, $entity);
        $this->createListener($this->client, [$entity::class], $logger, $registry)->preRemove($event);
    }

    /**
     * @param list<string> $classNames
     */
    private function createListener(
        ClientInterface $client,
        array $classNames = [\stdClass::class],
        ?LoggerInterface $logger = null,
        ?MetadataRegistryInterface $registry = null,
    ): IndexListener {
        return new IndexListener($client, $classNames, $logger ?? $this->logger, $registry);
    }

    /**
     * @template T of PostPersistEventArgs|PostUpdateEventArgs|PreRemoveEventArgs
     * @param class-string<T> $eventClass
     * @return T
     */
    private function createEvent(string $eventClass, object $entity): PostPersistEventArgs|PostUpdateEventArgs|PreRemoveEventArgs
    {
        $classMetadata = $this->createStub(ClassMetadata::class);
        $classMetadata->method('getName')->willReturn($entity::class);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturn($classMetadata);

        return new $eventClass($entity, $em);
    }
}
