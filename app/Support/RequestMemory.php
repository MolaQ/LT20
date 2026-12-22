<?php

namespace App\Support;

use ReflectionClass;

/**
 * Pamięć na czas jednego żądania (22.12.2026): klasy, które trzymają ustawienia i zestawienia w statycznych tablicach.
 * Worker kolejki robi wiele zadań w jednym procesie, więc bez czyszczenia liczyłby według ustawień z chwili startu.
 */
final class RequestMemory
{
    /** @var list<class-string> */
    private const CLASSES = [
        AwardRace::class,
        Champions::class,
        CompetitionColors::class,
        CompetitionHistory::class,
        Crests::class,
        Departures::class,
        Designation::class,
        HallOfFame::class,
        Ownership::class,
        PlayerStats::class,
        SeasonArchive::class,
        Squad::class,
        Standings::class,
    ];

    public static function flush(): void
    {
        foreach (self::CLASSES as $class) {
            foreach ((new ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                match ((string) $property->getType()) {
                    'array' => $property->setValue(null, []),
                    '?array' => $property->setValue(null, null),
                    default => null,
                };
            }
        }
    }
}
