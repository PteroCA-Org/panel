<?php

namespace App\Core\Tests\Unit\Service\Server\ServerConfiguration;

use App\Core\Contract\Pterodactyl\Application\PterodactylAdapterInterface;
use App\Core\Contract\Pterodactyl\Application\PterodactylServersInterface;
use App\Core\DTO\Pterodactyl\Application\PterodactylServer;
use App\Core\Entity\Server;
use App\Core\Entity\ServerProduct;
use App\Core\Entity\User;
use App\Core\Enum\PermissionEnum;
use App\Core\Service\Event\EventContextService;
use App\Core\Service\Pterodactyl\PterodactylApplicationService;
use App\Core\Service\Server\ServerConfiguration\ServerConfigurationOptionService;
use App\Core\Service\Server\ServerConfiguration\ServerConfigurationStartupService;
use Exception;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class ServerConfigurationOptionServiceTest extends TestCase
{
    private const EGG_ID = 15;
    private const IMAGE = 'ghcr.io/pterodactyl/yolks:java_21';

    /**
     * @dataProvider optionProvider
     */
    public function testOnlyEditableOptionsCanBeChanged(
        array $eggOptions,
        ?PermissionEnum $permission,
        string $key,
        string $value,
        bool $allowed,
    ): void {
        $servers = $this->createMock(PterodactylServersInterface::class);
        $servers->method('getServer')->willReturn(new PterodactylServer([
            'egg' => self::EGG_ID,
            'container' => ['startup_command' => 'old', 'image' => 'old', 'environment' => []],
            'relationships' => ['egg' => ['docker_images' => ['Java 21' => self::IMAGE]]],
        ]));
        $servers->expects($allowed ? $this->once() : $this->never())->method('updateServerStartup');

        $adapter = $this->createMock(PterodactylAdapterInterface::class);
        $adapter->method('servers')->willReturn($servers);
        $pterodactyl = $this->createMock(PterodactylApplicationService::class);
        $pterodactyl->method('getApplicationApi')->willReturn($adapter);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        $product = $this->createMock(ServerProduct::class);
        $product->method('getEggsConfiguration')->willReturn(json_encode([self::EGG_ID => ['options' => $eggOptions]]));
        $server = $this->createMock(Server::class);
        $server->method('getId')->willReturn(1);
        $server->method('getPterodactylServerId')->willReturn(1);
        $server->method('getPterodactylServerIdentifier')->willReturn('abc');
        $server->method('getServerProduct')->willReturn($product);
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('hasPermission')->willReturnCallback(fn ($checked) => $checked === $permission);

        if (!$allowed) {
            $this->expectException(Exception::class);
        }

        (new ServerConfigurationOptionService(
            $pterodactyl,
            new ServerConfigurationStartupService($pterodactyl),
            $dispatcher,
            new RequestStack(),
            (new ReflectionClass(EventContextService::class))->newInstanceWithoutConstructor(),
        ))->updateServerStartupOption($server, $user, $key, $value);
    }

    public function optionProvider(): iterable
    {
        $editable = ['value' => 'x', 'user_viewable' => 'on', 'user_editable' => 'on'];
        $locked = ['value' => 'x', 'user_viewable' => 'on'];

        yield 'locked startup' => [['startup' => $locked], null, 'startup', 'new', false];
        yield 'missing configuration' => [[], null, 'startup', 'new', false];
        yield 'locked image' => [['docker_image' => $locked, 'startup' => $editable], null, 'docker_image', self::IMAGE, false];
        yield 'editable startup' => [['startup' => $editable], null, 'startup', 'new', true];
        yield 'editable image' => [['docker_image' => $editable], null, 'docker_image', self::IMAGE, true];
        yield 'image outside the egg' => [['docker_image' => $editable], null, 'docker_image', 'evil/image', false];
        yield 'admin with server access' => [['startup' => $locked], PermissionEnum::ACCESS_SERVERS, 'startup', 'new', true];
        yield 'admin with server edit' => [['startup' => $locked], PermissionEnum::EDIT_SERVER, 'startup', 'new', true];
    }
}
