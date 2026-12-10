<?php

namespace App\Services\Integrations;

class PublicIntegrationStatus
{
    /**
     * Describes implemented scope, not live availability. No provider is contacted here.
     * The shared catalogue may replace its five planned entries with these entries.
     */
    public function entries(): array
    {
        return [
            [
                'id' => 'zarc', 'name' => 'Zoneamento Agrícola de Risco Climático', 'provider' => 'MAPA / ZARC',
                'category' => 'Proagro', 'status' => 'partial', 'availability' => 'not_checked',
                'publicManualAvailable' => true, 'manualQueryKinds' => ['zarc-catalog'],
                'localOfficialAvailable' => true,
                'description' => 'Catálogo oficial CKAN e consulta manual de snapshots locais versionados por safra, município IBGE, cultura, solo, ciclo e decêndio. A ingestão integral é uma ação CLI limitada e explicitamente aprovada; nunca ocorre ao abrir a página. SHA-256, revisão, licença e proveniência são preservados. Os códigos originais de decêndio não têm legenda percentual comprovada no dicionário e não são convertidos em risco percentual ou enquadramento Proagro.',
                'data' => ['Snapshots integrais locais com proveniência', 'Seleção manual e paginação fixada à versão', 'Códigos originais sem elegibilidade ou percentual inferido'],
                'blocker' => 'OFFICIAL_CODE_INTERPRETATION_NOT_ASSERTED',
                'officialSources' => [['label' => 'Catálogo e dicionário MAPA', 'url' => ZarcPublicCatalog::DATASET_URL]],
            ],
            [
                'id' => 'SICOR', 'name' => 'SICOR — referência pública MDCR', 'provider' => 'Banco Central',
                'category' => 'Proagro', 'status' => 'partial', 'availability' => 'not_checked',
                'publicManualAvailable' => true, 'manualQueryKinds' => ['sicor-custeio'],
                'description' => 'Adaptador manual do contrato público MDCR v2 por código IBGE, ano, mês e produto opcional. Limites: um município/mês, últimos seis anos, 100 linhas e 256 KiB; resultados truncados não são totais. Swagger e catálogo OData confirmados em 19/11/2026, mas as consultas mínimas de dados retornaram HTTP 500 nessa verificação; não há comprovação de disponibilidade de dados ao vivo. Exclusivamente agregados públicos, sem acesso ao cadastro bancário ou contratos individuais.',
                'data' => ['Agregados públicos de custeio por produto', 'Sem CPF/CNPJ, clientes, contratos ou conta bancária'],
                'officialSources' => [['label' => 'Contrato público BCB / MDCR v2', 'url' => SicorPublicReference::DOCUMENTATION_URL]],
            ],
            [
                'id' => 'CEMADEN', 'name' => 'CEMADEN', 'provider' => 'CEMADEN / PED',
                'category' => 'Clima', 'status' => 'partial', 'availability' => 'not_checked',
                'publicManualAvailable' => false, 'blocker' => 'PROVIDER_AUTHORIZATION_REQUIRED',
                'description' => 'Conferência local manual de autorização, termos e JWT, sem consultar o fornecedor. O adaptador PED 2.0.2 permite somente um catálogo manual de estações por município, após habilitação e acesso legítimo: até 100 estações, 128 KiB e oito segundos. Permanece desabilitado por padrão; medições e acumulados continuam bloqueados. Nenhum login é contornado e o catálogo não alimenta histórico INMET, alertas ou laudos.',
                'data' => ['Conferência local sem rede', 'Catálogo de estações condicionado a autorização; sem medições'],
                'officialSources' => [['label' => 'Documentação PED CEMADEN', 'url' => 'https://sws.cemaden.gov.br/PED/api/ui/']],
            ],
            [
                'id' => 'Epagri / Ciram', 'name' => 'Epagri / Ciram', 'provider' => 'Epagri / Ciram',
                'category' => 'Clima regional', 'status' => 'partial', 'availability' => 'not_checked',
                'publicManualAvailable' => false, 'blocker' => 'PROVIDER_LOGIN_AND_TERMS_REQUIRED',
                'description' => 'O guia oferece um checklist manual e os acessos oficiais para cadastro, termos e solicitação. O portal exige login e não há contrato comprovado de API anônima: aquisição automatizada e importação permanecem bloqueadas. O manual não autoriza scraping e nenhum arquivo arbitrário é apresentado como observação oficial autenticada.',
                'data' => ['Checklist e acessos oficiais', 'Sem aquisição ou importação de dados'],
                'officialSources' => [['label' => 'Portal oficial e manual Epagri/Ciram', 'url' => 'https://ciram.epagri.sc.gov.br/dadosambientaispublicos/index.jsp']],
            ],
            [
                'id' => 'Troca de carbono', 'name' => 'Carbono — dossiê preparatório', 'provider' => 'Sem provedor contratado',
                'category' => 'Sustentabilidade', 'status' => 'partial', 'availability' => 'not_checked',
                'publicManualAvailable' => false, 'blocker' => 'METHODOLOGY_AND_CONTRACT_REQUIRED',
                'description' => 'Preparação manual de dossiê privado, versionado e idempotente por gleba na aba Área e glebas, com referências verificadas de vistorias e PDFs próprios. Metodologia, contrato, direitos e verificação independente permanecem pendentes: não há cálculo de carbono, créditos, certificação, preço, registro ou negociação. A regulamentação do SBCE não certifica a gleba e NDVI, área ou CAR não são convertidos em créditos.',
                'data' => ['Dossiê preparatório privado por gleba', 'Sem créditos, cálculo ou certificação'],
                'officialSources' => [['label' => 'Sistema Brasileiro de Comércio de Emissões — Fazenda', 'url' => 'https://www.gov.br/fazenda/pt-br/composicao/orgaos/mercado-de-carbono/mercado-de-carbono']],
            ],
        ];
    }
}
