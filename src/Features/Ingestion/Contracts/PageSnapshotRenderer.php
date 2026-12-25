<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Contracts;

interface PageSnapshotRenderer
{
    public function render(PageSnapshotRequest $request): RenderedPageSnapshot;
}
