<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Relatório climático - {{ $report['area']['name'] }}</title>
    <style>
        @page { margin: 30px 32px 42px; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; line-height: 1.45; color: #23332b; }
        h1 { font-size: 21px; margin: 4px 0 12px; color: #006a43; }
        h2 { font-size: 13px; margin: 18px 0 7px; color: #006a43; }
        p { margin: 5px 0; }
        .brand { color: #006a43; font-size: 16px; font-weight: bold; }
        .notice { border-left: 4px solid #b77900; background: #fff8e6; padding: 10px; }
        .muted { color: #59685e; }
        .hash { font-size: 8px; word-wrap: break-word; }
        table { border-collapse: collapse; width: 100%; margin-top: 6px; }
        th, td { padding: 6px; border-bottom: 1px solid #dfe7df; text-align: left; vertical-align: top; }
        th { background: #edf5ef; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        footer { position: fixed; bottom: -25px; font-size: 8px; color: #59685e; }
        .page:after { content: counter(page); }
    </style>
</head>
<body>
    <footer>Cvale / Horizon — Síntese de indícios modelados | Página <span class="page"></span></footer>
    <div class="brand">Cvale / Horizon</div>
    <h1>Relatório de indícios climáticos</h1>
    <div class="notice"><strong>Não é laudo pericial nem confirmação de dano.</strong><br>{{ $report['disclaimer'] }}</div>
    <h2>Área e identificação</h2>
    <p><strong>{{ $report['area']['name'] }}</strong> | Gleba {{ $report['banking']['plotNumber'] }}</p>
    <p>Associado: {{ $report['banking']['operation']['associateName'] }} | Documento: {{ $report['banking']['operation']['documentMasked'] }}</p>
    @if ($report['banking']['refBacen'])
        <p>Referência cadastral: {{ $report['banking']['refBacen'] }}</p>
    @endif
    @if ($report['banking']['operation']['city'] && $report['banking']['operation']['state'])
        <p>Localização cadastrada: {{ $report['banking']['operation']['city'] }}/{{ $report['banking']['operation']['state'] }}</p>
    @endif
    @if ($report['area']['crop'])
        <p>Cultura declarada ao fim do período: {{ $report['area']['crop'] }}. Declaração não comprova estágio da lavoura.</p>
    @endif
    <p>Período: {{ $report['temporal']['fromDate'] }} a {{ $report['temporal']['toDate'] }} | Emissão UTC: {{ $report['generatedAt'] }}</p>
    <p class="hash">Relatório: {{ $report['reportId'] }}<br>SHA-256 da geometria: {{ $report['area']['geometryFingerprint'] }}</p>
    <h2>Síntese e cobertura</h2>
    <p>{{ $report['summary']['executiveSummary'] }}</p>
    <p>{{ $report['evidenceSummary']['selection'] }}</p>
    <p>Classificação técnica: <strong>{{ $report['technicalAssessment']['classification'] }}</strong>. Confiança: {{ $report['technicalAssessment']['confidence'] }}. Prioridade de verificação: <strong>{{ $report['overallScore'] }}/100</strong>; não é probabilidade de dano.</p>
    <table>
        <thead><tr><th>Tipo de indício</th><th>Prioridade</th><th>Classificação</th><th>Total modelado</th></tr></thead>
        <tbody>
        @foreach ($report['occurrences'] as $occurrence)
            <tr>
                <td>{{ $occurrence['title'] }}</td>
                <td>{{ $occurrence['score'] }}/100</td>
                <td>{{ ['critical' => 'Crítica', 'high' => 'Alta', 'moderate' => 'Moderada', 'low' => 'Baixa'][$occurrence['severity']] }}</td>
                <td>{{ $report['evidenceSummary']['categoryTotals'][$occurrence['id']] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <h2>Evidências principais ({{ $report['evidenceSummary']['shown'] }} de {{ $report['evidenceSummary']['total'] }})</h2>
    <p class="muted">Seleção por severidade e, em seguida, data mais recente. Não é uma lista integral. A série e os registros diários completos permanecem disponíveis no relatório eletrônico autenticado.</p>
    @if (count($report['pdfEvidence']) === 0)
        <p>Nenhum indício pelas regras disponíveis nos dias utilizáveis. Isso não comprova ausência de ocorrência nas lacunas nem ausência de dano.</p>
    @else
        <table>
            <thead><tr><th style="width: 14%">Data</th><th style="width: 25%">Indício</th><th>Detalhe modelado</th></tr></thead>
            <tbody>
            @foreach ($report['pdfEvidence'] as $evidence)
                <tr><td>{{ $evidence['date'] }}</td><td>{{ $evidence['title'] }}<br><span class="muted">{{ ['critical' => 'Crítica', 'high' => 'Alta', 'medium' => 'Moderada', 'low' => 'Baixa'][$evidence['severity']] }}</span></td><td>{{ $evidence['detail'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
    <h2>Observações oficiais</h2>
    <p>{{ count($report['officialObservations']['daily']) }} dia(s) com medições utilizáveis em {{ count($report['officialObservations']['stations']) }} estação(ões) relacionada(s).</p>
    <table>
        <thead><tr><th>Data</th><th>Estação</th><th>Medições reportadas</th></tr></thead>
        <tbody>
        @foreach ($report['officialObservations']['daily'] as $observation)
            <tr>
                <td>{{ $observation['date'] }}</td>
                <td>{{ $observation['stationCode'] }}</td>
                <td>
                    @if ($observation['rainMm'] !== null) Chuva: {{ $observation['rainMm'] }} mm. @endif
                    @if ($observation['minTempC'] !== null) Mínima: {{ $observation['minTempC'] }} °C. @endif
                    @if ($observation['maxTempC'] !== null) Máxima: {{ $observation['maxTempC'] }} °C. @endif
                    @if ($observation['maxGustKmh'] !== null) Rajada: {{ $observation['maxGustKmh'] }} km/h. @endif
                    @if ($observation['maxWindKmh'] !== null) Vento: {{ $observation['maxWindKmh'] }} km/h. @endif
                    @if ($observation['meanHumidityPct'] !== null) Umidade média: {{ $observation['meanHumidityPct'] }}%. @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p>NASA FIRMS: {{ count($report['officialObservations']['fireDetections']) }} detecção(ões) térmica(s) dentro do período e raio cobertos pela fonte.</p>
    <h2>Evidência orbital e NDVI</h2>
    <p>{{ $report['satellite']['scenes90d'] }} cena(s) Sentinel-2 L2A; {{ count($report['satellite']['ndvi']['readings']) }} leitura(s) NDVI utilizável(is); {{ count($report['satellite']['ndvi']['discardedDates']) }} data(s) descartada(s) por cobertura insuficiente.</p>
    <p>{{ $report['satellite']['vigor']['label'] }}. {{ $report['satellite']['vigor']['rangeLabel'] }}.</p>
    <table>
        <thead><tr><th>Data</th><th>NDVI médio</th><th>Faixa</th><th>Cobertura válida</th></tr></thead>
        <tbody>
        @foreach ($report['satellite']['ndvi']['readings'] as $reading)
            <tr>
                <td>{{ $reading['date'] }}</td>
                <td>{{ number_format($reading['mean'], 3, ',', '.') }}</td>
                <td>{{ number_format($reading['min'], 3, ',', '.') }} a {{ number_format($reading['max'], 3, ',', '.') }}</td>
                <td>{{ number_format($reading['validRatio'] * 100, 1, ',', '.') }}%</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <h2>Fontes, integridade e limitações</h2>
    <table>
        <thead><tr><th>Fonte</th><th>Status</th><th>Cobertura</th><th>Detalhe</th></tr></thead>
        <tbody>
        @foreach ($report['technicalSources'] as $source)
            <tr>
                <td>{{ $source['provider'] }}</td>
                <td>{{ $source['status'] }}</td>
                <td>{{ $source['coverage'] ? $source['coverage']['from'].' a '.$source['coverage']['to'] : '' }}</td>
                <td>{{ $source['detail'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p>Obtenção da série UTC: {{ $report['provenance']['retrievedAt'] }} | Fuso da série: {{ $report['provenance']['timezone'] }}</p>
    <p class="hash">SHA-256 do snapshot de origem: {{ $report['provenance']['snapshotHash'] }}</p>
    <p>Esta emissão combina o snapshot climático persistido, medições oficiais, detecções FIRMS e cenas Copernicus vinculadas à mesma gleba. Não houve uso de IA.</p>
    <p class="notice">{{ $report['climateEvidence']['caveat'] }}</p>
</body>
</html>
