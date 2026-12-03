<?php

declare(strict_types=1);

namespace Enabel\Typesense\Tests\Unit;

use Enabel\Typesense\Client;
use Enabel\Typesense\Collection;
use Enabel\Typesense\Document\DenormalizerInterface;
use Enabel\Typesense\Document\DocumentNormalizerInterface;
use Enabel\Typesense\Metadata\DocumentMetadata;
use Enabel\Typesense\Metadata\MetadataRegistryInterface;
use Enabel\Typesense\Schema\SchemaBuilderInterface;
use Enabel\Typesense\Type\IntType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Typesense\Collections;
use Typesense\Exceptions\ObjectAlreadyExists;

final class ClientTest extends TestCase
{
    private MetadataRegistryInterface&Stub $registry;
    private DocumentNormalizerInterface&Stub $normalizer;
    private SchemaBuilderInterface&Stub $schemaBuilder;
    private DenormalizerInterface&Stub $denormalizer;
    private DocumentMetadata $metadata;

    protected function setUp(): void
    {
        $this->metadata = new DocumentMetadata(
            collection: 'products',
            className: 'App\Entity\Product',
            idProperty: 'id',
            idType: new IntType(),
            fields: [],
        );

        $this->registry = $this->createStub(MetadataRegistryInterface::class);
        $this->registry->method('get')->willReturn($this->metadata);
        $this->normalizer = $this->createStub(DocumentNormalizerInterface::class);
        $this->schemaBuilder = $this->createStub(SchemaBuilderInterface::class);
        $this->denormalizer = $this->createStub(DenormalizerInterface::class);
    }

    public function testItReturnsACollectionInstance(): void
    {
        $tsCollection = $this->createStub(\Typesense\Collection::class);
        $collections = $this->expectCollectionLookup($tsCollection);

        $collection = $this->createClient($collections)->collection('App\Entity\Product');

        self::assertInstanceOf(Collection::class, $collection);
    }

    public function testItThrowsWhenDenormalizerIsNotRegistered(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No denormalizer registered for "App\Entity\Unknown"');

        $unknownMetadata = new DocumentMetadata(
            collection: 'unknown',
            className: 'App\Entity\Unknown',
            idProperty: 'id',
            idType: new IntType(),
            fields: [],
        );
        $this->registry = $this->createStub(MetadataRegistryInterface::class);
        $this->registry->method('get')->willReturn($unknownMetadata);

        $client = new Client(
            $this->createStub(\Typesense\Client::class),
            $this->registry,
            $this->normalizer,
            $this->schemaBuilder,
            [],
        );

        $client->collection('App\Entity\Unknown');
    }

    public function testItBuildsSchemaAndCallsSdkOnCreate(): void
    {
        $schema = ['name' => 'products', 'fields' => []];
        $schemaBuilder = $this->createMock(SchemaBuilderInterface::class);
        $schemaBuilder->expects(self::once())
            ->method('build')
            ->with($this->metadata)
            ->willReturn($schema);

        $tsCollection = $this->createStub(\Typesense\Collection::class);
        $tsCollection->method('exists')->willReturn(false);
        $collections = $this->expectCollectionLookup($tsCollection);

        $collections->expects(self::once())
            ->method('create')
            ->with($schema)
            ->willReturn([]);

        $this->createClient($collections, $schemaBuilder)->create('App\Entity\Product');
    }

    public function testItSkipsCreateIfCollectionAlreadyExists(): void
    {
        $schema = ['name' => 'products', 'fields' => []];
        $this->schemaBuilder->method('build')->willReturn($schema);

        $tsCollection = $this->createStub(\Typesense\Collection::class);
        $tsCollection->method('exists')->willReturn(true);
        $collections = $this->expectCollectionLookup($tsCollection);

        $collections->expects(self::never())->method('create');

        $this->createClient($collections)->create('App\Entity\Product');
    }

    public function testItHandlesObjectAlreadyExistsRaceCondition(): void
    {
        $schema = ['name' => 'products', 'fields' => []];
        $this->schemaBuilder->method('build')->willReturn($schema);

        $tsCollection = $this->createStub(\Typesense\Collection::class);
        $tsCollection->method('exists')->willReturn(false);
        $collections = $this->expectCollectionLookup($tsCollection);

        $collections->expects(self::once())
            ->method('create')
            ->willThrowException(new ObjectAlreadyExists('Already exists'));

        $this->createClient($collections)->create('App\Entity\Product');
    }

    public function testItDeletesTheCollectionOnDrop(): void
    {
        $tsCollection = $this->createMock(\Typesense\Collection::class);
        $tsCollection->expects(self::once())->method('delete')->willReturn([]);
        $collections = $this->expectCollectionLookup($tsCollection);

        $this->createClient($collections)->drop('App\Entity\Product');
    }

    private function expectCollectionLookup(\Typesense\Collection $tsCollection): Collections&MockObject
    {
        $collections = $this->createMock(Collections::class);
        $collections->expects(self::once())
            ->method('offsetGet')
            ->with('products')
            ->willReturn($tsCollection);

        return $collections;
    }

    private function createClient(Collections $collections, ?SchemaBuilderInterface $schemaBuilder = null): Client
    {
        $typesenseClient = $this->createStub(\Typesense\Client::class);
        $typesenseClient->method('getCollections')->willReturn($collections);

        return new Client(
            $typesenseClient,
            $this->registry,
            $this->normalizer,
            $schemaBuilder ?? $this->schemaBuilder,
            ['App\Entity\Product' => $this->denormalizer],
        );
    }
}
