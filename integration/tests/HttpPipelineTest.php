<?php

declare(strict_types=1);

use Componenta\App\Console\Command\BuildCommand;
use Componenta\ClassFinder\ClassIterator;
use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Http\ResponderConfigProvider;
use Componenta\App\Build\ApplicationBuildOrchestrator;
use Componenta\App\Build\BuildStore;
use Componenta\App\Build\PreparedBuild;
use Componenta\Interceptor\AttributeInterceptor;
use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\Http\Attribute\Respond;
use Componenta\Interceptor\Http\Paginate;
use Componenta\Interceptor\PipelineInterface;
use Componenta\Interceptor\Scope;
use Componenta\Interceptor\Serialization\Attribute\Serialize;
use Componenta\Stdlib\Paginator;
use Componenta\Stdlib\PathResolver;
use Componenta\Stdlib\PathResolverInterface;
use Componenta\Tokenizer\ClassInfo;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final class HttpInterceptionTarget
{
    #[Respond(201, 'application/json')]
    #[Serialize]
    #[Paginate(Paginate::FIELD_COUNT, Paginate::FIELD_PAGE)]
    public function items(): Paginator
    {
        return new Paginator(['a', 'b'], limit: 2, offset: 2, totalCount: 6);
    }
}
final class IntegrationArrayableNormalizer implements NormalizerInterface
{
    public function getSupportedTypes(?string $format): array
    {
        return [\Componenta\Arrayable\Arrayable::class => true];
    }
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof \Componenta\Arrayable\Arrayable;
    }
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        return $data->toArray();
    }
}
it('preserves the native HTTP pipeline without building interceptor metadata', function (): void {
    $root = sys_get_temp_dir() . '/interceptor_http_' . bin2hex(random_bytes(8));
    mkdir($root);
    $reads = 0;
    $create = static function (bool $runtimeOnly = false) use ($root, &$reads) {
        $source = new ClassIterator((static function () use ($runtimeOnly, &$reads): Generator {
            if ($runtimeOnly) {
                throw new RuntimeException('runtime discovery is forbidden');
            }
            ++$reads;
            yield new ClassInfo(HttpInterceptionTarget::class);
        })());
        $http = new Psr17Factory();
        $composition = (new ConfigFactory())->create(
            new Environment([]),
            new \Componenta\App\ConfigProvider(),
            new \Componenta\App\Console\ConfigProvider(),
            new \Componenta\Interceptor\ConfigProvider(),
            new \Componenta\Interceptor\App\ConfigProvider(),
            new ResponderConfigProvider(),
            static function () use ($root, $source, $http): array {
                return [
                    'interceptors.map_file' => 'interceptors.php',
                    \Componenta\Interceptor\ConfigKey::HTTP_INTERCEPTORS => [AttributeInterceptor::class],
                    \Componenta\Config\ConfigKey::DEPENDENCIES => [
                        \Componenta\Config\ConfigKey::SERVICES => [
                            PathResolverInterface::class => new PathResolver($root),
                            \Componenta\App\ConfigKey::DISCOVERY_SOURCE => $source,
                            ResponseFactoryInterface::class => $http,
                            StreamFactoryInterface::class => $http,
                            SerializerInterface::class => new Serializer([new IntegrationArrayableNormalizer()], [new JsonEncoder()]),
                        ],
                        \Componenta\Config\ConfigKey::FACTORIES => [
                            BuildStore::class => static fn (): BuildStore => new BuildStore($root . '/build'),
                            BuildCommand::class => static fn (\Componenta\Config\ContainerValue $container): BuildCommand => new BuildCommand(
                                static fn (): PreparedBuild => $container->get(ApplicationBuildOrchestrator::class)->build(),
                            ),
                        ],
                    ],
                ];
            },
        );
        return (new ContainerFactory())->create($composition->config, $composition->dependencies);
    };
    $run = static function (PipelineInterface $pipeline): array {
        $target = new HttpInterceptionTarget();
        $request = new ServerRequest('GET', '/items?limit=2&offset=2');
        $context = CallableContext::scoped(Scope::HTTP, [$target, 'items'], attributes: [ServerRequestInterface::class => $request]);
        $response = $pipeline->handle($context);
        expect($response)->toBeInstanceOf(ResponseInterface::class);
        return [$response->getStatusCode(), $response->getHeaderLine('Content-Type'), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    };
    try {
        $container = $create();
        $pipeline = $container->get(PipelineInterface::class);
        $expected = [201, 'application/json', ['count' => 6, 'page' => 2, 'results' => ['a', 'b']]];
        expect($run($pipeline))->toBe($expected);
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($container->get(BuildCommand::class));
        $output = new BufferedOutput();
        foreach ([['command' => 'list'], ['command' => 'app:build', '--help' => true]] as $input) {
            expect($application->run(new ArrayInput($input), $output))->toBe(0);
        }
        expect($reads)->toBe(0);
        expect($application->run(new ArrayInput(['command' => 'app:build']), $output))->toBe(0);
        expect($reads)->toBe(0)->and(is_file($root . '/interceptors.php'))->toBeFalse();
        $prepared = $create(true)->get(PipelineInterface::class);
        expect($run($prepared))->toBe($expected)->and($run($prepared))->toBe($expected);
    } finally {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
});

it('loads the checkout and installs the interceptor dependencies from release archives', function (): void {
    expect(realpath(\Composer\InstalledVersions::getInstallPath('componenta/interceptor-app')))
        ->toBe(realpath(dirname(__DIR__, 2)));

    $installed = json_decode(
        file_get_contents(dirname(__DIR__) . '/vendor/composer/installed.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $packages = array_column($installed['packages'], null, 'name');

    foreach (['interceptor', 'serialize-interceptor', 'http-respond-interceptor', 'http-paginate-interceptor', 'http-pagination', 'http-responder', 'di', 'config', 'app'] as $package) {
        $package = $packages['componenta/' . $package];
        expect($package['installation-source'])->toBe('dist')
            ->and($package['dist']['type'])->toBe('zip')
            ->and($package['version'])->toMatch('/^v?\d+\.\d+\.\d+$/D');
    }
});
