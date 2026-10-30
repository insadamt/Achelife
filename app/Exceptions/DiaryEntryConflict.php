<?php

// Reports an optimistic Diary write conflict without replacing either editor's draft.
// Depends on the currently persisted revision and readable text returned to the conflict UI.

namespace App\Exceptions;

use RuntimeException;

class DiaryEntryConflict extends RuntimeException
{
    public function __construct(public readonly int $currentRevision, public readonly string $savedText)
    {
        parent::__construct('This entry changed in another editor. Your draft has not been saved.');
    }
}
