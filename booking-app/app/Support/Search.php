<?php

namespace App\Support;

/**
 * Search boxes match what people type literally: % and _ are not
 * wildcards (PostgreSQL's default LIKE escape is the backslash).
 */
final class Search
{
    /** The ILIKE pattern for "contains $term". */
    public static function contains(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }
}
