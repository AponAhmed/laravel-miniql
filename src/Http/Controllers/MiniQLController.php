<?php

namespace MiniQL\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MiniQL\Facades\MiniQL;
use MiniQL\Schema\SchemaRegistry;

class MiniQLController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->json()->all();

        if (empty($payload['query']) && empty($payload['mutation'])) {
            return response()->json([
                'data'   => null,
                'errors' => [['message' => 'Request must contain a [query] or [mutation] key.']],
            ], 400);
        }

        try {
            $result = MiniQL::execute($payload);

            // 200 = all good, 207 = some data + some errors, 422 = nothing succeeded.
            $status = empty($result['errors']) ? 200 : (empty($result['data']) ? 422 : 207);

            return response()->json($result, $status);

        } catch (\Throwable $e) {
            if (config('miniql.errors.log_errors', true)) {
                logger()->error('[MiniQL] ' . $e->getMessage(), ['exception' => $e]);
            }

            $error = [
                'message' => config('miniql.errors.expose_sql', false)
                    ? $e->getMessage()
                    : 'An internal error occurred.',
            ];

            if (config('miniql.errors.expose_trace', false)) {
                $error['trace'] = $e->getTraceAsString();
            }

            return response()->json(['data' => null, 'errors' => [$error]], 500);
        }
    }

    /**
     * Introspection endpoint — returns schema as JSON.
     */
    public function schema(SchemaRegistry $registry): JsonResponse
    {
        if (!config('miniql.introspection.enabled', true)) {
            abort(403, 'Schema introspection is disabled.');
        }

        return response()->json([
            'schema'  => $registry->introspect(),
            'version' => '1.2',
        ]);
    }
}
