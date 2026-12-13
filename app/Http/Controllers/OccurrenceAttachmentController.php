<?php

namespace App\Http\Controllers;

use App\Domain\PTRP\Services\OccurrencePrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class OccurrenceAttachmentController extends Controller
{
    public function __construct(
        private OccurrencePrivacyService $privacy,
    ) {}

    public function details(Request $request, string $id): JsonResponse
    {
        abort_unless(config('occurrences.ui_enabled', false), 404);
        $version = $request->query('version');
        $versionInt = is_numeric($version) ? (int) $version : null;

        $details = $this->privacy->protectedDetails(Auth::user(), $id, $versionInt);

        return response()->json($details, 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function download(Request $request, string $id): Response
    {
        abort_unless(config('occurrences.ui_enabled', false), 404);
        $version = $request->query('version');
        $versionInt = is_numeric($version) ? (int) $version : null;

        return $this->privacy->download(Auth::user(), $id, $versionInt);
    }
}
