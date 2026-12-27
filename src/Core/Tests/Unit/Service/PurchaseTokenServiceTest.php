<?php

namespace App\Core\Tests\Unit\Service;

use App\Core\Entity\PurchaseToken;
use App\Core\Entity\User;
use App\Core\Repository\PurchaseTokenRepository;
use App\Core\Service\PurchaseTokenService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class PurchaseTokenServiceTest extends TestCase
{
    public function testTokenConsumedByThisRequestIsAccepted(): void
    {
        $this->createService(true)->validateAndConsumeToken('token', new User(), 'renew');
        $this->addToAssertionCount(1);
    }

    public function testTokenConsumedByConcurrentRequestIsRejected(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->createService(false)->validateAndConsumeToken('token', new User(), 'renew');
    }

    private function createService(bool $consumed): PurchaseTokenService
    {
        $repository = $this->createMock(PurchaseTokenRepository::class);
        $repository->method('findValidToken')->willReturn($this->createMock(PurchaseToken::class));
        $repository->expects($this->once())->method('consumeToken')->willReturn($consumed);

        return new PurchaseTokenService($repository);
    }
}
