<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange\Result;

/** A bounded, cursor-paginated report. */
class Report
{
    public function __construct(private readonly Run $run, private readonly array $rows, private readonly int $cursor)
    {
    }

    /** @return \KramKit\ProductImport\Model\Exchange\Result\Run */
    public function getRun(): Run
    {
        return $this->run;
    }

    /** @return \KramKit\ProductImport\Model\Exchange\Result\Row[] */
    public function getRows(): array
    {
        return $this->rows;
    }

    /** @return int */
    public function getNextCursor(): int
    {
        return $this->cursor;
    }
}
