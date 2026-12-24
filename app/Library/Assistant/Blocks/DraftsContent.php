<?php

namespace App\Library\Assistant\Blocks;

/** An action whose preview is also a piece of content the customer may want to read in full or edit. */
interface DraftsContent
{
    /**
     * @param  array<string, mixed>  $args  the validated arguments the preview was prepared from
     * @return list<array<string, mixed>>
     */
    public function blocks(array $args): array;
}
