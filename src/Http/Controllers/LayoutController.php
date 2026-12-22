<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * @deprecated Use DatagridLayoutController. Kept so that existing references do not break.
 */
class LayoutController extends DatagridLayoutController
{
    /**
     * @deprecated Use index().
     */
    public function getByPage(string $pageKey): JsonResponse
    {
        return $this->index(request(), $pageKey);
    }
}
