<?php

declare(strict_types=1);

namespace Jukto\Dompdf\Font;

use Jukto\Dompdf\Exception\DamagedFontException;

/**
 * Big-endian numbers in a binary string. Reading past the end throws, so a
 * damaged font cannot go unnoticed.
 *
 * @internal
 */
final class Bytes
{
    public readonly int $length;

    public function __construct(public readonly string $data)
    {
        $this->length = \strlen($data);
    }

    private function check(int $at, int $size): void
    {
        if ($at < 0 || $size < 0 || $at + $size > $this->length) {
            throw new DamagedFontException('The font is damaged: its data ends too early');
        }
    }

    public function u8(int $at): int
    {
        $this->check($at, 1);

        return \ord($this->data[$at]);
    }

    public function u16(int $at): int
    {
        $this->check($at, 2);

        return (\ord($this->data[$at]) << 8) | \ord($this->data[$at + 1]);
    }

    public function i16(int $at): int
    {
        $value = $this->u16($at);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    public function u32(int $at): int
    {
        return ($this->u16($at) << 16) | $this->u16($at + 2);
    }

    public function i32(int $at): int
    {
        $value = $this->u32($at);

        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }

    public function slice(int $at, int $size): string
    {
        $this->check($at, $size);

        return substr($this->data, $at, $size);
    }

    /** @return list<int> */
    public function u16s(int $at, int $count): array
    {
        return $count === 0 ? [] : self::unpack('n*', $this->slice($at, $count * 2));
    }

    /** @return list<int> */
    public function u32s(int $at, int $count): array
    {
        return $count === 0 ? [] : self::unpack('N*', $this->slice($at, $count * 4));
    }

    /** @return list<int> */
    private static function unpack(string $format, string $data): array
    {
        /** @var array<int, int> $values */
        $values = unpack($format, $data);

        return array_values($values);
    }
}
