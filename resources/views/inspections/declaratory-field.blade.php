<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Vistoria de campo declaratória</title>
    <style>
        @page { margin: 30px 34px 38px; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #17251b; line-height: 1.45; }
        h1 { font-size: 17px; margin-bottom: 5px; }
        h2 { font-size: 12px; margin-top: 20px; border-bottom: 1px solid #c8d3cb; padding-bottom: 4px; }
        h3 { font-size: 10px; margin-bottom: 3px; }
        .notice { border: 1px solid #a47722; background: #fff9eb; padding: 10px; }
        .muted { color: #526357; }
        .text { white-space: pre-wrap; overflow-wrap: break-word; word-wrap: break-word; }
        .hash { font-size: 8px; word-wrap: break-word; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 5px; text-align: left; vertical-align: top; border-bottom: 1px solid #e0e6e1; }
        th { width: 29%; color: #526357; }
    </style>
</head>
<body>
    <h1>Registro declaratório de vistoria de campo</h1>
    <p class="muted">Documento privado · {{ $inspection['schemaVersion'] }} · Registro {{ $inspection['id'] }}</p>
    <div class="notice">{{ $inspection['provenance']['limitations'] }}</div>

    <h2>Identificação importada no momento do registro</h2>
    <table>
        <tr><th>Operação / referência</th><td>{{ $inspection['context']['operation']['reference'] ?? 'Não informada' }}<br>{{ $inspection['context']['operation']['id'] }}</td></tr>
        <tr><th>Associado</th><td>{{ $inspection['context']['operation']['associateName'] ?? 'Não informado' }}</td></tr>
        <tr><th>Gleba</th><td>{{ $inspection['context']['plot']['number'] }}<br>{{ $inspection['context']['plot']['id'] }}</td></tr>
        <tr><th>Município / UF</th><td>{{ $inspection['context']['operation']['city'] ?? 'Não informado' }} / {{ $inspection['context']['operation']['state'] ?? '—' }}</td></tr>
        <tr><th>Cultura financiada (referência)</th><td>{{ $inspection['context']['operation']['financedCrop'] }}</td></tr>
    </table>
    <p class="muted">A identificação importada não comprova a realização da visita nem a localização das observações. A geometria não foi reinterpretada por este documento.</p>

    <h2>Informações da visita — declaradas, não verificadas</h2>
    <table>
        <tr><th>Data declarada da visita</th><td>{{ \Carbon\CarbonImmutable::parse($inspection['declaration']['visitDate'])->format('d/m/Y') }}</td></tr>
        <tr><th>Responsável declarado pela visita</th><td>{{ $inspection['declaration']['visitorName'] }}</td></tr>
        <tr><th>Função declarada</th><td>{{ $inspection['declaration']['visitorRole'] }}</td></tr>
        <tr><th>Participantes declarados</th><td class="text">{{ $inspection['declaration']['attendees'] ?? 'Não informados' }}</td></tr>
        <tr><th>Cultura observada (declaração)</th><td>{{ $inspection['declaration']['observedCrop'] }}</td></tr>
        <tr><th>Estádio informado (declaração)</th><td>{{ $inspection['declaration']['cropStage'] ?? 'Não informado' }}</td></tr>
    </table>

    @foreach ([
        'purpose' => 'Objetivo declarado',
        'methodology' => 'Método e abrangência declarados',
        'fieldConditions' => 'Condições de campo descritas pelo declarante',
        'observations' => 'Observações declaradas',
        'limitations' => 'Limitações informadas pelo declarante',
        'recommendations' => 'Encaminhamentos sugeridos pelo declarante',
    ] as $field => $label)
        <h2>{{ $label }}</h2>
        <div class="text">{{ $inspection['declaration'][$field] ?? 'Não informados' }}</div>
    @endforeach

    <h2>Proveniência e limites</h2>
    <p>Registrado pela conta autenticada <strong>{{ $inspection['provenance']['recordedBy']['name'] }}</strong> (ID {{ $inspection['provenance']['recordedBy']['id'] }}) em {{ \Carbon\CarbonImmutable::parse($inspection['createdAt'])->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i:s P') }}.</p>
    <p>A conta confirmou expressamente o caráter declaratório. A pessoa que digitou o registro pode não ser a pessoa indicada como responsável pela visita. Os nomes e a função declarados não constituem validação profissional.</p>
    <p><strong>Sem assinatura coletada, sem ART coletada e sem aprovação técnica ou bancária.</strong> Não houve consulta externa, análise por IA ou determinação automática de evento, dano ou produtividade neste fluxo. Correções devem ser registradas em outra vistoria, preservando este registro histórico.</p>
    <p>O PDF reproduz a versão imutável registrada, não o estado futuro da operação ou da gleba. Seu acesso exige sessão autorizada da mesma conta e workspace; não há anexo público.</p>
    <p class="hash">SHA-256 do registro: {{ $inspection['payloadHash'] }}<br>SHA-256 da geometria de referência: {{ $inspection['context']['plot']['geometryHash'] }}<br>Versão do contexto: {{ $inspection['context']['version'] }}</p>
</body>
</html>
