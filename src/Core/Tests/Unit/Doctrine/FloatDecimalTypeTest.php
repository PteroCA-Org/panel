<?php

namespace App\Core\Tests\Unit\Doctrine;

use App\Core\Doctrine\Type\FloatDecimalType;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use PHPUnit\Framework\TestCase;

class FloatDecimalTypeTest extends TestCase
{
    public function testHydratesFloatSoUnchangedValuesAreNotDirty(): void
    {
        $type = new FloatDecimalType();
        $platform = new MySQLPlatform();

        $this->assertSame(10.0, $type->convertToPHPValue('10.00', $platform));
        $this->assertNull($type->convertToPHPValue(null, $platform));
        $this->assertSame('NUMERIC(10, 2)', $type->getSQLDeclaration(['precision' => 10, 'scale' => 2], $platform));
    }
}
