<?php

namespace App\Core\Tests\Unit\EventSubscriber\Product;

use App\Core\Entity\Product;
use App\Core\EventSubscriber\Product\ProductEventSubscriber;
use App\Core\Service\Product\NestEggsCacheService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ProductEventSubscriberTest extends TestCase
{
    private const CONFIGURATION = '{"15":{"options":[]},"16":{"options":[]}}';

    public function testProductKeepsItsEggsWhenPterodactylReturnsNoEggs(): void
    {
        $product = $this->load([]);

        $this->assertSame([15, 16], $product->getEggs());
        $this->assertSame(self::CONFIGURATION, $product->getEggsConfiguration());
    }

    public function testEggsDeletedInPterodactylAreStillRemoved(): void
    {
        $product = $this->load([15, 99]);

        $this->assertSame([15], $product->getEggs());
        $this->assertSame('{"15":{"options":[]}}', $product->getEggsConfiguration());
        $this->assertSame(1, $product->getSanitizedEggsCount());
    }

    private function load(array $availableEggIds): Product
    {
        $product = new Product();
        $product->setNest(5)->setEggs([15, 16])->setEggsConfiguration(self::CONFIGURATION);

        $eggs = $this->createMock(NestEggsCacheService::class);
        $eggs->method('getEggIdsForNest')->willReturn($availableEggIds);

        (new ProductEventSubscriber($eggs, new NullLogger()))->postLoad(
            new PostLoadEventArgs($product, $this->createMock(EntityManagerInterface::class))
        );

        return $product;
    }
}
