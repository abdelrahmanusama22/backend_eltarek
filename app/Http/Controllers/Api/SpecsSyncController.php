<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SpecsSyncProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SpecsSyncController extends Controller
{
    /**
     * Receive pushed car specifications from Consumer Protection System over HTTPS.
     */
    public function store(Request $request, SpecsSyncProcessor $processor): JsonResponse
    {
        $validated = $request->validate([
            'cars' => ['present', 'array'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $result = $processor->process($validated['cars'], $dryRun);

        return response()->json([
            'dry_run' => $result['dry_run'],
            'window' => [
                'min' => $result['window']['min'],
                'max' => $result['window']['max'],
            ],
            'received' => $result['received'],
            'matched' => $result['matched'],
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
            'unmatched' => $result['unmatched'],
            'skipped_empty_specs' => $result['skipped_empty_specs'],
            'skipped_out_of_window' => $result['skipped_out_of_window'],
            'activated' => $result['activated'],
            'deactivated' => $result['deactivated'],
            'engine_summaries_backfilled' => $result['engine_summaries_backfilled'],
        ]);
    }
}
