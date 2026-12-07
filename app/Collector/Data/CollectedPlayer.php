<?php

namespace App\Collector\Data;

use App\Collector\Support\Names;

final class CollectedPlayer
{
    public function __construct(
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly bool $serbian,
        public readonly ?string $externalId = null,
    ) {}

    /** "Novak Djokovic" style name, first name first. */
    public static function fromFirstLast(string $full, bool $serbian, ?string $externalId = null): self
    {
        [$first, $last] = Names::splitFirstLast($full);
        return new self($first, $last, $serbian, $externalId);
    }

    /** "Djokovic Novak" or "DJOKOVIC Novak" style name, surname first. */
    public static function fromLastFirst(string $full, bool $serbian, ?string $externalId = null): self
    {
        [$first, $last] = Names::splitLastFirst($full);
        return new self($first, $last, $serbian, $externalId);
    }

    public function fullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }
}
