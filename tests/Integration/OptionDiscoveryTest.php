<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Tests\Integration;

use LogicException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use SuperKernel;
use SuperKernel\Annotator\AnnotationCollector;
use SuperKernel\Annotator\Model\AttributeMetadata;
use SuperKernel\Annotator\Model\PackageAnnotations;
use SuperKernel\Config\Exception\ConfigurationNotFoundException;
use SuperKernel\Context\ApplicationContext;
use SuperKernel\Contract\ConfigInterface;
use SuperKernel\Di\Container;
use SuperKernel\Mysql\Config\MysqlConfig;
use SuperKernel\Mysql\Config\MysqlOptionLoader;
use SuperKernel\Mysql\EntityManager;
use SuperKernel\Mysql\Exception\InvalidMysqlConfigurationException;
use SuperKernel\Mysql\Factory\MysqlFactory;
use SuperKernel\Mysql\Pool\MysqlPool;
use SuperKernel\Mysql\Tests\Fixture\MysqlConfigurationItems;
use SuperKernel\Mysql\Tests\Fixture\MysqlServiceConsumer;
use SuperKernel\Mysql\Tests\Fixture\SingleMysqlConfiguration;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OptionDiscoveryTest extends TestCase
{
    /** @throws Throwable When the registry or loader cannot be resolved */
    public function testNamedItemsAreDiscoveredAndRetainedByConfig(): void
    {
        $container = $this->container(MysqlConfigurationItems::class);
        $source = $container->get(MysqlConfigurationItems::class);
        self::assertInstanceOf(MysqlConfigurationItems::class, $source);
        $factory = $container->get(MysqlFactory::class);
        self::assertInstanceOf(MysqlFactory::class, $factory);

        try {
            $factory->get('missing');
            self::fail('An unknown name must fail without loading an item.');
        } catch (ConfigurationNotFoundException $exception) {
            self::assertSame('No MySQL configuration item is registered for this name.', $exception->getMessage());
            self::assertSame([], $source->calls);
        }

        $loader = $container->get(MysqlOptionLoader::class);
        self::assertInstanceOf(MysqlOptionLoader::class, $loader);
        $registry = $container->get(ConfigInterface::class);
        self::assertInstanceOf(ConfigInterface::class, $registry);
        $default = $loader->get();

        self::assertSame($default, $registry->get(MysqlConfig::class));
        self::assertSame($default, $loader->get('primary'));
        self::assertNotSame($default, $loader->get('archive'));
        self::assertSame([
            'primary' => 1,
            'archive' => 1,
        ], $source->calls);
    }

    /** @throws Throwable When the item cannot be resolved */
    public function testANamedItemIsValidatedBeforeBorrowing(): void
    {
        $container = $this->container(MysqlConfigurationItems::class);
        $source = $container->get(MysqlConfigurationItems::class);
        self::assertInstanceOf(MysqlConfigurationItems::class, $source);
        $source->archivePort = 0;
        $factory = $container->get(MysqlFactory::class);
        self::assertInstanceOf(MysqlFactory::class, $factory);

        $this->expectException(InvalidMysqlConfigurationException::class);
        $this->expectExceptionMessageIs('The MySQL TCP port must be between 1 and 65535.');

        $factory->get('archive');
    }

    /** @throws Throwable When the services cannot be injected */
    public function testServicesAreInjectedWithoutLoadingItemsOrOpeningAConnection(): void
    {
        $container = $this->container(SingleMysqlConfiguration::class);
        $source = $container->get(SingleMysqlConfiguration::class);
        self::assertInstanceOf(SingleMysqlConfiguration::class, $source);
        $consumer = $container->get(MysqlServiceConsumer::class);
        self::assertInstanceOf(MysqlServiceConsumer::class, $consumer);

        self::assertSame($consumer->factory, $container->get(MysqlFactory::class));
        self::assertSame($consumer->pool, $container->get(MysqlPool::class));
        self::assertSame($consumer->entities, $container->get(EntityManager::class));
        self::assertSame(0, $source->calls);

        $consumer->pool->close();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The MySQL pool is closed.');

        $consumer->factory->get();
    }

    /** @throws Throwable When the item source or registry fails */
    public function testASoleItemMethodIsTheImplicitDefault(): void
    {
        $container = $this->container(SingleMysqlConfiguration::class);
        $registry = $container->get(ConfigInterface::class);
        self::assertInstanceOf(ConfigInterface::class, $registry);
        $source = $container->get(SingleMysqlConfiguration::class);
        self::assertInstanceOf(SingleMysqlConfiguration::class, $source);

        $item = $registry->get(MysqlConfig::class);

        self::assertInstanceOf(MysqlConfig::class, $item);
        self::assertSame($item, $registry->get(MysqlConfig::class, 'connection'));
        self::assertSame($source->host, $item->host);
        self::assertSame(1, $source->calls);
    }

    /** @throws Throwable When the container graph fails */
    public function testAnInstalledFactoryDoesNotHideAMissingConfigurationDeclaration(): void
    {
        $container = $this->container();
        $factory = $container->get(MysqlFactory::class);
        self::assertInstanceOf(MysqlFactory::class, $factory);

        $this->expectException(ConfigurationNotFoundException::class);

        $factory->get();
    }

    /**
     * @param class-string|null $source The class that declares the MySQL items, if any
     *
     * @throws ReflectionException When a production or fixture declaration cannot be reflected
     */
    private function container(?string $source = null): Container
    {
        $classes = [
            SuperKernel\Di\Definer\ProviderDefiner::class,
            SuperKernel\Di\Definer\FactoryDefiner::class,
            SuperKernel\Di\Definer\ClassDefiner::class,
            SuperKernel\Di\Resolver\FactoryResolver::class,
            SuperKernel\Di\Resolver\ProviderResolver::class,
            SuperKernel\Di\Resolver\ClassResolver::class,
            SuperKernel\Di\Resolver\PropertyResolver::class,
            SuperKernel\Di\Resolver\MethodResolver::class,
            SuperKernel\Di\PropertyHandler\AutowiredPropertyHandler::class,
            SuperKernel\Reflector\Provider\ReflectorProvider::class,
            SuperKernel\Config\Provider\ConfigProvider::class,
            SuperKernel\Mysql\Factory\MysqlFactory::class,
            SuperKernel\Mysql\Pool\MysqlPool::class,
            SuperKernel\Mysql\EntityManager::class,
        ];

        if (null !== $source) {
            $classes[] = $source;
        }

        $metadata = [];

        foreach ($classes as $class) {
            foreach (new ReflectionClass($class)->getAttributes() as $attribute) {
                $metadata[$class][] = new AttributeMetadata($attribute->newInstance());
            }
        }

        $container = new Container(new AnnotationCollector([
            new PackageAnnotations('super-kernel/mysql-test', null, $metadata, [], []),
        ]));
        ApplicationContext::setContainer($container);

        return $container;
    }
}
