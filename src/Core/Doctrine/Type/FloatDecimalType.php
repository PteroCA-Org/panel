<?php

namespace App\Core\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * DECIMAL column mapped to a float property.
 *
 * The built-in decimal type hydrates a string, so a float property always looks modified and is written
 * back on every flush, overwriting changes made by concurrent requests.
 */
class FloatDecimalType extends Type
{
    public const NAME = 'float_decimal';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getDecimalTypeDeclarationSQL($column);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
