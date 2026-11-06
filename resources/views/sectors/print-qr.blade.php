<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PontoFácil — QR Code do Setor {{ $sector->name }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm;
        }
        @media print {
            html, body {
                background: #ffffff !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                height: auto !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .no-print {
                display: none !important;
            }
            .poster-sheet {
                box-shadow: none !important;
                margin: 0 auto !important;
                width: 100% !important;
                max-width: 180mm !important;
                padding: 10mm 12mm !important;
                border: 2px solid #0f172a !important;
                border-radius: 16px !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
                page-break-after: avoid !important;
                break-after: avoid !important;
            }
        }
    </style>
</head>
<body class="bg-slate-100 text-slate-900 antialiased min-h-screen py-6 px-4 print:py-0 print:px-0 print:bg-white">

    <!-- Barra de ações na tela (oculta na impressão) -->
    <div class="max-w-[180mm] mx-auto mb-5 flex flex-wrap items-center justify-between gap-3 no-print bg-white border border-slate-200 rounded-xl px-4 py-3 shadow-sm">
        <div class="flex items-center gap-3">
            @php
                $backUrl = auth()->user()?->isAdmin()
                    ? route('admin.sectors')
                    : route('admin.my-sectors');
            @endphp
            <a href="{{ $backUrl }}"
               class="inline-flex items-center gap-2 px-3.5 py-2 bg-slate-100 border border-slate-200 rounded-lg text-sm font-semibold text-slate-700 hover:bg-slate-200 transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                Voltar
            </a>
            <span id="qr-render-status" class="text-xs font-medium text-slate-500">
                Preparando cartaz para impressão...
            </span>
        </div>

        <button type="button"
                id="print-sector-qr-btn"
                onclick="triggerSectorQrPrint()"
                class="inline-flex items-center gap-2 px-5 py-2.5 bg-indigo-600 text-white rounded-lg text-sm font-bold hover:bg-indigo-700 transition shadow-sm cursor-pointer">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
            Imprimir QR Code
        </button>
    </div>

    <!-- Cartaz A4 Retrato (única área impressa) -->
    <main id="sector-qr-poster"
          data-qr-ready="false"
          data-sector-id="{{ $sector->id }}"
          class="poster-sheet max-w-[180mm] mx-auto bg-white border-2 border-slate-900 rounded-2xl shadow-lg p-8 sm:p-10 text-center flex flex-col items-center justify-between">

        <!-- Cabeçalho Institucional -->
        <header class="w-full border-b-2 border-slate-200 pb-5 mb-6">
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-indigo-700 mb-1">
                Sistema de Registro e Controle de Frequência
            </p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">
                PontoFácil — Registro Eletrônico de Ponto
            </h1>
            @if($company)
                <p class="text-sm font-semibold text-slate-600 mt-2">
                    {{ $company->corporate_name ?? $company->trade_name }}
                    @if($sector->establishment)
                        <span class="text-slate-400 mx-1">•</span> {{ $sector->establishment->name }}
                    @endif
                </p>
            @endif
        </header>

        <!-- Identificação do Setor em Destaque -->
        <section class="w-full mb-6">
            <span class="inline-block px-3.5 py-1 rounded-full bg-slate-100 border border-slate-300 text-[11px] font-bold uppercase tracking-widest text-slate-700 mb-2">
                Terminal Exclusivo do Setor
            </span>
            <h2 class="text-3xl sm:text-4xl font-black text-slate-950 uppercase tracking-tight leading-tight break-words">
                {{ $sector->name }}
            </h2>
            @if(! empty($sector->description))
                <p class="text-sm font-medium text-slate-600 mt-1.5 max-w-xl mx-auto">
                    {{ $sector->description }}
                </p>
            @endif
        </section>

        <!-- Área Central do QR Code -->
        <section class="my-2 flex flex-col items-center justify-center">
            <div class="p-5 bg-white border-4 border-slate-900 rounded-2xl shadow-sm inline-flex items-center justify-center">
                <canvas id="sector-qr-canvas" class="hidden" width="600" height="600"></canvas>
                <img id="sector-qr-image"
                     alt="QR Code do setor {{ $sector->name }}"
                     class="w-[260px] h-[260px] sm:w-[290px] sm:h-[290px] object-contain select-none" />
            </div>

            <div class="mt-3 inline-flex items-center gap-2 px-3 py-1 bg-slate-50 border border-slate-200 rounded-md">
                <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Chave:</span>
                <code class="text-xs font-mono font-bold text-slate-800 tracking-wider">{{ $sector->qr_code_hash }}</code>
            </div>
        </section>

        <!-- Instruções para o Funcionário -->
        <section class="w-full max-w-lg mt-6 bg-slate-50 border border-slate-200 rounded-xl p-4 text-left">
            <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-800 mb-2 text-center">
                Como registrar seu ponto neste setor
            </h3>
            <ol class="text-xs sm:text-sm text-slate-700 space-y-1.5 list-decimal list-inside font-medium">
                <li>Acesse o sistema <strong>PontoFácil</strong> pelo navegador do seu celular.</li>
                <li>Toque em <strong>Registrar Ponto</strong> e selecione a opção <strong>Leitor de QR Code</strong>.</li>
                <li>Aponte a câmera do celular para o <strong>QR Code acima</strong> para confirmar sua presença.</li>
            </ol>
        </section>

        <!-- Rodapé Normativo -->
        <footer class="w-full border-t border-slate-200 pt-4 mt-6 flex flex-col sm:flex-row items-center justify-between gap-2 text-[11px] text-slate-500 font-medium">
            <span>Portaria MTP nº 671/2021 (REP-P)</span>
            <span>Setor: <strong class="text-slate-700">{{ $sector->name }}</strong></span>
        </footer>
    </main>

    <script>
        const sectorQrValue = @json($sector->qr_code_hash);
        const shouldAutoPrint = @json((bool) $autoPrint);
        let qrReady = false;
        let autoPrintTriggered = false;

        function triggerSectorQrPrint() {
            if (!qrReady) {
                renderSectorPosterQr(true);
                return;
            }
            window.print();
        }

        function renderSectorPosterQr(forcePrintAfterRender = false) {
            const canvas = document.getElementById('sector-qr-canvas');
            const img = document.getElementById('sector-qr-image');
            const poster = document.getElementById('sector-qr-poster');
            const statusEl = document.getElementById('qr-render-status');

            if (!canvas || !img || !sectorQrValue) {
                return;
            }

            if (typeof window.QRCode === 'undefined') {
                setTimeout(() => renderSectorPosterQr(forcePrintAfterRender), 50);
                return;
            }

            window.QRCode.toCanvas(canvas, sectorQrValue, {
                width: 600,
                margin: 2,
                color: {
                    dark: '#0f172a',
                    light: '#ffffff'
                }
            }, function (error) {
                if (error) {
                    console.error('Erro ao gerar QR Code do setor:', error);
                    if (statusEl) {
                        statusEl.textContent = 'Erro ao renderizar QR Code.';
                    }
                    return;
                }

                const dataUrl = canvas.toDataURL('image/png');
                img.onload = function () {
                    qrReady = true;
                    if (poster) {
                        poster.setAttribute('data-qr-ready', 'true');
                    }
                    if (statusEl) {
                        statusEl.textContent = 'Cartaz pronto para impressão (1 página A4).';
                    }

                    if ((shouldAutoPrint && !autoPrintTriggered) || forcePrintAfterRender) {
                        autoPrintTriggered = true;
                        requestAnimationFrame(() => {
                            setTimeout(() => {
                                window.print();
                            }, 120);
                        });
                    }
                };
                img.src = dataUrl;
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => renderSectorPosterQr(false));
        } else {
            renderSectorPosterQr(false);
        }
    </script>
</body>
</html>

