<?php

namespace App\Http\Controllers;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\Company\Services\SectorScopeService;
use App\Models\Sector;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class SectorQrCodeController extends Controller
{
    /**
     * Exibe a visualização isolada de impressão (A4 retrato) do QR Code exclusivo de um setor.
     */
    public function print(Request $request, Sector $sector, SectorScopeService $scopeService): Response
    {
        $user = Auth::user();
        abort_unless($user !== null, 401);

        abort_unless(
            $scopeService->canViewSectorQrCode($user, $sector),
            403,
            'Você não tem permissão para visualizar ou imprimir o QR Code deste setor.'
        );

        abort_unless(
            $sector->hasCustomQrCode(),
            404,
            'Este setor não possui QR Code exclusivo configurado.'
        );

        $sector->loadMissing('establishment.company');
        $company = $sector->establishment?->company ?? CurrentCompany::get();
        $autoPrint = $request->boolean('print', false);

        return response()
            ->view('sectors.print-qr', [
                'sector' => $sector,
                'company' => $company,
                'autoPrint' => $autoPrint,
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
