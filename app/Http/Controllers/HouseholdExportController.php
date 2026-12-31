<?php

namespace App\Http\Controllers;

use App\Export\ExportContext;
use App\Export\ExportScope;
use App\Export\HouseholdExport;
use App\Models\Household;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads an export of a Household. The route has already checked that the User belongs to it; the ExportContext
 * checks that they may export this much of it.
 */
class HouseholdExportController extends Controller
{
    public function __invoke(Request $request, Household $household, string $format, HouseholdExport $export): StreamedResponse
    {
        $requested = $request->input('scope', ExportScope::Visible->value);
        $scope = is_string($requested) ? ExportScope::tryFrom($requested) : null;

        abort_if($scope === null, 404);

        $context = ExportContext::for($household, $request->user(), $scope);

        $json = $format === 'json';
        $write = function (string $bytes): void {
            echo $bytes;
        };

        return response()->streamDownload(
            fn () => $json ? $export->json($context, $write) : $export->csv($context, $write),
            $export->filename($context, $json ? 'json' : 'zip'),
            [
                'Content-Type' => $json ? 'application/json; charset=utf-8' : 'application/zip',
                // The file holds decrypted data for this User only: no browser, proxy or server may keep a copy.
                'Cache-Control' => 'no-store, private',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
