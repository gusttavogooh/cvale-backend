<?php

namespace App\Http\Controllers;

use App\Services\AnaTelemetry;
use App\Services\Integrations\PublicIntegrationStatus;
use App\Services\Proagro\RsStations;
use Illuminate\Http\JsonResponse;

class IntegrationStatusController extends Controller
{
    public function __invoke(PublicIntegrationStatus $publicIntegrations): JsonResponse
    {
        $anaEnabled = AnaTelemetry::enabled();
        $rsStationsEnabled = RsStations::enabled();
        $integrations = [
            [
                'id' => 'laravel', 'name' => 'Base de dados e autenticação', 'provider' => 'Laravel',
                'category' => 'Plataforma', 'status' => 'partial',
                'description' => 'Autenticação, carteira, mapas de áreas, fotos de campo privadas, previsão multiáreas, histórico climático persistente, fontes meteorológicas atuais, assistente, arquivos, comunicações administrativas e alertas básicos estão migrados. As demais análises continuam em migração.',
                'data' => ['Usuários e permissões', 'Operações e glebas', 'Mapas e cadastro de áreas', 'Previsão e histórico climático', 'Fontes atuais', 'Assistente persistente', 'Arquivos', 'Modelos e convites', 'Alertas básicos'],
            ],
            [
                'id' => 'ana', 'name' => 'ANA', 'provider' => 'Agência Nacional de Águas e Saneamento Básico',
                'category' => 'Recursos hídricos', 'status' => $anaEnabled ? 'partial' : 'planned',
                'description' => $anaEnabled
                    ? 'Consulta manual de estações e medições públicas habilitada somente neste ambiente local. Não alimenta relatórios, alertas ou a carteira.'
                    : 'Consulta manual de estações e medições ainda não habilitada neste ambiente. Não há integração automática com operações, relatórios ou alertas.',
                'data' => ['Catálogo de estações', 'Horário informado pela fonte', 'Nível, vazão e chuva quando disponíveis'],
                'localManualAvailable' => $anaEnabled,
                'officialSources' => [
                    ['label' => 'Serviço de telemetria ANA', 'url' => 'https://telemetriaws1.ana.gov.br/ServiceANA.asmx'],
                    ['label' => 'Consulta de medições', 'url' => 'https://telemetriaws1.ana.gov.br/ServiceANA.asmx?op=DadosHidrometeorologicos'],
                ],
            ],
            [
                'id' => 'sicar', 'name' => 'Cadastro Ambiental Rural', 'provider' => 'SICAR / Serviço Florestal Brasileiro',
                'category' => 'Território', 'status' => 'partial',
                'description' => 'Oportunidades consulta imóveis públicos ativos por UF. A camada CAR do mapa é ativada manualmente e consulta os limites declarados da região visível, com orçamento de feições e cobertura parcial explícita. Nenhuma das consultas compara códigos com a carteira ou confirma titularidade.',
                'data' => ['Código CAR', 'Área e município informados', 'Situação e condição cadastral', 'Polígonos públicos por região visível, sem vínculo presumido'],
                'officialSources' => [
                    ['label' => 'Serviço SICAR', 'url' => 'https://geoserver.car.gov.br/geoserver/sicar/wfs'],
                ],
            ],
            [
                'id' => 'forecast-weather', 'name' => 'Previsão meteorológica', 'provider' => 'Open-Meteo',
                'category' => 'Clima', 'status' => 'partial',
                'description' => config('services.open_meteo.enabled') === true
                    ? 'Previsão manual por gleba e consulta multiáreas implementadas com cache e cotas compartilhadas. O monitoramento de sete dias admite opt-in horário por operação e gera indícios privados a partir dos snapshots locais completos e vigentes. Não confirma observação ou dano; a chave e o plano não são verificados nesta tela.'
                    : 'Previsão manual e multiáreas implementadas e testadas com HTTP simulado. O serviço comercial está desabilitado. Há agendamento horário opt-in por operação, avisos privados de execução e indícios modelados de snapshots salvos, sem nova aquisição pelo feed de alertas.',
                'data' => ['Previsão diária de 7, 14 ou 16 dias', 'API sazonal de 30, 60 ou 90 dias', 'Indícios calculados e avisos oficiais separados'],
            ],
            [
                'id' => 'historical-weather', 'name' => 'Histórico meteorológico', 'provider' => 'Open-Meteo',
                'category' => 'Clima', 'status' => 'partial',
                'description' => config('services.open_meteo.enabled') === true
                    ? 'Histórico comercial manual por operação e gleba, com processamento retomável e snapshots modelados no MySQL. A série salva permite relatório/PDF de síntese sem nova consulta comercial. A chave e o plano não são verificados nesta tela; não gera laudos nem alertas automáticos.'
                    : 'Histórico persistente e relatório/PDF de síntese implementados e testados com evidências sintéticas. O serviço comercial está desabilitado; consultas salvas continuam legíveis e podem alimentar a síntese sem chamar o fornecedor.',
                'data' => ['Jobs e cobertura por gleba', 'Indícios paginados e versionados', 'Série normalizada e hash de integridade', 'Proveniência obtida pelo servidor'],
                'officialSources' => [
                    ['label' => 'Arquivo histórico Open-Meteo', 'url' => 'https://open-meteo.com/en/docs/historical-weather-api'],
                ],
            ],
            [
                'id' => 'openweather', 'name' => 'Condições e previsão OpenWeather', 'provider' => 'OpenWeather',
                'category' => 'Clima', 'status' => 'partial',
                'description' => config('services.openweather.enabled') === true
                    ? 'Broker de One Call, visão geral e geocodificação implementado com cache e cotas compartilhadas. A disponibilidade do fornecedor não é consultada nesta tela.'
                    : 'One Call, visão geral e geocodificação implementados e testados com HTTP simulado. O serviço pago permanece desabilitado no servidor.',
                'data' => ['Condições atuais e previsão One Call', 'Visão geral meteorológica', 'Geocodificação reversa'],
            ],
            [
                'id' => 'inmet', 'name' => 'INMET', 'provider' => 'INMET',
                'category' => 'Clima', 'status' => 'partial',
                'description' => 'Avisos municipais e referência de estação próxima, além de histórico observado manual por gleba e até 31 dias no mesmo ano publicado. O arquivo anual oficial é lido com intervalos HTTP limitados e salvo privadamente no MySQL, com estação, distância, qualidade, lacunas e integridade. Não é medição na gleba nem consulta horária atual; a cobertura depende da publicação do INMET.',
                'data' => ['Avisos e abrangência municipal', 'Catálogo de estações até 100 km', 'Medições horárias publicadas, estação até 60 km e período UTC', 'Evidência persistida com CRC-32 e SHA-256, sem chuva presumida'],
            ],
            [
                'id' => 'metar', 'name' => 'METAR/SPECI', 'provider' => 'NOAA AWC e IEM',
                'category' => 'Clima', 'status' => 'partial',
                'description' => 'Consulta manual dos boletins das últimas 12 h em até três aeródromos próximos, com prioridade às correções COR. Medições do aeroporto não confirmam condições ou danos na gleba.',
                'data' => ['Boletim bruto e horário', 'Vento, temperatura, visibilidade e pressão quando informados'],
            ],
            [
                'id' => 'Simepar', 'name' => 'Simepar/IAT', 'provider' => 'Simepar/IAT/ANA',
                'category' => 'Clima regional', 'status' => 'partial',
                'description' => 'Consulta manual da rede pública Águas Paraná. O serviço legado usa HTTP; transporte, lacunas e qualidade não são tratados como uma série completa ou validada.',
                'data' => ['Estações até 40 km', 'Soma das leituras de chuva disponíveis nas últimas 24 h'],
            ],
            [
                'id' => 'firms', 'name' => 'Focos de calor', 'provider' => 'NASA FIRMS',
                'category' => 'Monitoramento', 'status' => 'partial',
                'description' => config('services.firms.enabled') === true
                    ? 'Consulta FIRMS implementada com snapshots, fontes e cobertura explícitos. A proximidade usa polígonos validados localmente; o salvamento exige cobertura completa.'
                    : 'Consulta, análise de proximidade e salvamento estão implementados. Habilite a fonte no servidor para consultar; nenhum foco foi presumido ou simulado como dado real.',
                'data' => ['Detecções públicas FIRMS', 'Distribuição por horário', 'Proximidade às bordas das áreas', 'Vínculos privados no MySQL', 'Fotos de campo privadas e manuais, separadas dos focos FIRMS'],
                'officialSources' => [['label' => 'NASA FIRMS', 'url' => 'https://firms.modaps.eosdis.nasa.gov/']],
            ],
            [
                'id' => 'brevo', 'name' => 'Comunicações administrativas', 'provider' => 'Brevo',
                'category' => 'Comunicação', 'status' => 'partial',
                'description' => config('services.brevo.enabled') === true
                    ? 'Modelos, convites, auditoria e envio pelos canais habilitados no servidor estão implementados. Convites não concedem acesso automaticamente.'
                    : 'Modelos, convites e histórico usam o MySQL. O envio externo está desabilitado no servidor e retorna indisponibilidade, sem marcar uma mensagem como enviada.',
                'data' => ['Modelos de mensagens', 'Convites e revogação', 'Auditoria de envios'],
            ],
            [
                'id' => 'defesa-civil-rs', 'name' => 'Defesa Civil RS', 'provider' => 'Defesa Civil RS',
                'category' => 'Clima regional', 'status' => $rsStationsEnabled ? 'partial' : 'planned',
                'description' => $rsStationsEnabled
                    ? 'Consulta manual da estação regional mais próxima, sem enviar a localização da gleba. Não alimenta relatórios ou alertas.'
                    : 'Consulta manual de estações ainda não habilitada neste ambiente.',
                'data' => ['Estações públicas', 'Medições e qualidade informadas pela fonte'],
                'officialSources' => [
                    ['label' => 'Rede Hidrometeorológica da Defesa Civil RS', 'url' => 'https://sistemas.defesacivil.rs.gov.br/api-redehidrometeorologica'],
                ],
            ],
        ];
        $integrations[] = [
            'id' => 'copernicus', 'name' => 'Imagens e índices orbitais', 'provider' => 'Copernicus Data Space / STAC e S3',
            'category' => 'Imagens', 'status' => 'partial',
            'description' => config('services.copernicus.enabled') === true
                ? 'Sentinel-2 L2A/L1C e radar Sentinel-1 GRD IW VV/VH via STAC/S3, com processamento local, autorização por área e cache privado. Radar calibrado em sigma0, sem correção de terreno. Landsat exige liberação S3 e ativação separada. Comparação NDVI somente Sentinel-2; acesso e disponibilidade remotos não são verificados nesta tela.'
                : 'Imagens ópticas, radar e índices implementados e testados com HTTP simulado. O processamento CDSE está desabilitado; relatórios e miniaturas não adquirem clima nem imagens automaticamente.',
            'data' => ['Catálogo privado por área e período', 'Sentinel-2 10/20 m; Sentinel-1 radar; Landsat 8/9 30 m', 'Índices ópticos e comparação Sentinel-2 com cobertura válida explícita', 'Referências climáticas e regionais somente de fontes salvas e autorizadas'],
            'officialSources' => [
                ['label' => 'Catálogo STAC CDSE', 'url' => 'https://documentation.dataspace.copernicus.eu/APIs/STAC.html'],
                ['label' => 'Acesso S3 CDSE', 'url' => 'https://documentation.dataspace.copernicus.eu/APIs/S3.html'],
            ],
        ];
        $integrations[] = [
            'id' => 'openai', 'name' => 'Assistência de inteligência artificial', 'provider' => 'OpenAI',
            'category' => 'Inteligência', 'status' => 'partial',
            'description' => config('services.openai.enabled') === true
                ? 'Conversas privadas e auditoria administrativa implementadas. Respostas textuais, imagem atual e áudio opcional usam cotas compartilhadas. Três ferramentas de leitura técnica de dados salvos exigem consentimento por mensagem e acesso revalidado; não adquirem clima, leem conteúdo de arquivos ou estimam rendimento. A disponibilidade comercial não é consultada nesta tela.'
                : 'Conversas privadas persistem no MySQL e a auditoria é exclusiva do superadmin. Texto, imagem, áudio e consultas técnicas autorizadas foram testados com HTTP simulado; o provedor comercial está desabilitado. As três ferramentas leem somente dados técnicos já salvos, mediante consentimento por mensagem, sem nova aquisição de clima, conteúdo de arquivos ou previsão de rendimento.',
            'data' => ['Conversas e mensagens privadas', 'Retrato cadastral agregado da própria conta', 'Consultas técnicas salvas com consentimento por mensagem e acesso revalidado', 'Imagem PNG, JPEG ou WebP', 'Voz e leitura opcionais', 'Fotos de campo com análise manual e habilitação específica', 'Auditoria administrativa'],
        ];
        $integrations[] = [
            'id' => 'climate-report-management', 'name' => 'Gestão de relatórios climáticos', 'provider' => 'Laravel / MySQL',
            'category' => 'Gestão', 'status' => 'partial',
            'description' => 'Visão global de metadados das sínteses efetivamente persistidas, exclusiva do superadmin, com documentos mascarados, cobertura e proveniência. Não inclui operações sem síntese, fotos, conversas privadas ou score de risco. Confere o payload da página, sem revalidar a fonte original ou o conteúdo dos PDFs.',
            'data' => ['Registros de todas as contas', 'Filtros de registro em UTC', 'Cobertura do período emitido', 'Proveniência e SHA-256', 'Estado dos vínculos de PDF'],
        ];
        $integrations[] = [
            'id' => 'current-weather-monitor', 'name' => 'Monitoramento meteorológico vigente', 'provider' => 'Open-Meteo',
            'category' => 'Clima', 'status' => 'partial',
            'description' => config('services.open_meteo.enabled') === true
                ? 'Verificações manuais e agendamento horário com opt-in por operação persistem no MySQL, com lotes retomáveis, notificações privadas de execução e indícios modelados derivados das evidências salvas. Geometria, importador, fonte e cotas são revalidados; o Scheduler precisa estar ativo. Licença e disponibilidade comercial não são consultadas aqui.'
                : 'Verificações manuais, agendamento horário opt-in, notificações de execução e alertas privados de indícios modelados implementados. O fornecedor comercial permanece desabilitado; não há aquisição pelo feed de alertas. Evidências locais completas e vigentes podem gerar indícios, com reconhecimento e revisão; não confirmam ocorrência observada ou dano.',
            'data' => ['Retratos privados por operação', 'Lotes de até três glebas', 'Indícios modelados de sete dias em UTC', 'Cotas compartilhadas e retomada', 'Agendamento horário por ativação explícita', 'Notificações system de execução e weather de indícios locais', 'Deduplicação, proveniência e reconhecimento por revisão'],
        ];
        $integrations[] = [
            'id' => 'field-inspections', 'name' => 'Vistorias de campo declaradas', 'provider' => 'Laravel / MySQL',
            'category' => 'Documentos', 'status' => 'partial',
            'description' => 'Registro manual privado por gleba, com contexto versionado do cadastro, idempotência e PDF real com integridade. O conteúdo é declarado pelo usuário, sem verificação independente. Não é laudo oficial, assinatura, ART, aprovação ou confirmação de dano ou produtividade; os demais tipos de laudo ainda dependem de contrato.',
            'data' => ['Declarações por conta e workspace autorizados', 'Histórico de contexto da operação e gleba', 'PDF privado idempotente com SHA-256'],
        ];
        $integrations[] = [
            'id' => 'retention-preview', 'name' => 'Prévia de retenção', 'provider' => 'Laravel / MySQL',
            'category' => 'Gestão', 'status' => 'partial',
            'description' => 'Simulação manual exclusiva do superadmin, com prazo hipotético não persistido, agregados e dependências. Examina até mil registros por fonte e tem orçamento de cinco segundos, sem estimar o restante. Não existe política de retenção aprovada: todos os candidatos permanecem bloqueados e nenhum dado, arquivo ou cache é excluído ou agendado para limpeza.',
            'data' => ['Contagens e tamanhos no recorte', 'Referências e bloqueios explícitos', 'Sem conteúdo privado, exclusão ou alteração de política'],
        ];
        $integrations = array_merge($integrations, $publicIntegrations->entries());
        $summary = ['total' => count($integrations), 'configured' => 0, 'limited' => 0, 'partial' => 0, 'planned' => 0];
        foreach ($integrations as &$integration) {
            $summary[$integration['status']]++;
            $integration['availability'] = 'not_checked';
        }
        unset($integration);

        return response()->json([
            'generatedAt' => now()->utc()->toISOString(),
            'summary' => $summary,
            'integrations' => $integrations,
        ])->header('Cache-Control', 'private, no-store');
    }
}
