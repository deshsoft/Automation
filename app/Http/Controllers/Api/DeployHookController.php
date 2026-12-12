<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Called by the GitHub deploy workflow after the files are uploaded by FTP:
 * clears the caches and updates the database. Protected by SYSTEM_TOKEN.
 */
class DeployHookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('app.system_token');

        if ($token === '' || ! hash_equals($token, (string) $request->header('X-System-Token'))) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        $output = [];

        foreach (['optimize:clear' => [], 'migrate' => ['--force' => true]] as $command => $parameters) {
            $exitCode = Artisan::call($command, $parameters);
            $output[$command] = trim(Artisan::output());

            if ($exitCode !== 0) {
                Log::error('After-deploy command failed', ['command' => $command, 'output' => $output[$command]]);

                return response()->json(['message' => "{$command} failed.", 'output' => $output], 500);
            }
        }

        Log::info('After-deploy finished');

        return response()->json(['message' => 'Done.', 'output' => $output]);
    }
}
