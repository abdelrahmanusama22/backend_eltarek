<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShowroomController extends Controller
{
    public function filter(Request $request): JsonResponse
    {
        $maxPrice = $request->filled('max_price') ? $request->integer('max_price') : null;

        $trimConstraint = static function ($q) use ($maxPrice): void {
            $q->where('active', true)
                ->where('is_on_hold', false)
                ->where('price_egp', '>', 0);

            if ($maxPrice !== null) {
                $q->where('price_egp', '<=', $maxPrice);
            }
        };

        $query = Vehicle::query()
            ->published()
            ->with(['trims' => function ($q) use ($trimConstraint): void {
                $trimConstraint($q);
                $q->orderBy('price_egp');
            }])
            ->whereHas('trims', $trimConstraint);

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->integer('brand_id'));
        }

        if ($request->filled('year')) {
            $query->where('year', $request->integer('year'));
        }

        $vehicles = $query->get()->map->toApi(true);

        return response()->json([
            'success' => true,
            'data' => $vehicles,
        ]);
    }
}
