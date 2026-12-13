<?php

namespace Makermind\Erd4dev\View\Components;

use ArtisanFlow\WireFlow\View\Components\WireFlow;

/** Keep WireFlow's configuration and event bridge, with progressive node DOM. */
class BatchedFlow extends WireFlow
{
    public function render()
    {
        return view('erd::components.batched-flow');
    }
}
