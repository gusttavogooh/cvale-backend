# ZARC local — contrato e composição

As evidências históricas abaixo se referem ao projeto de origem e não atestam
que esses dados estejam disponíveis na instalação independente da Cvale.

## Evidência e alcance

Conferência pública em 19/11/2026:

- MAPA: <https://dados.agricultura.gov.br/dataset/tabua-de-risco-zoneamento-agricola-de-risco-climatico>.
- Dataset CKAN `6d3d141c-885e-41a4-ab7f-dc8ff323b96f`.
- Safra anual **2026/2027**, recurso `139e5a60-1f43-4cc8-aeab-a35dbbf816c0`, revisão `99a2136c-5c3d-48e4-8cb9-22dfa4afefd6`.
- Dicionário PDF lido: recurso `bebb0ebb-bc75-460c-b900-a7a1ebd87bee`, revisão `57aca15c-84a7-4050-97f1-9ca0d5372afe`, 833.290 bytes, SHA-256 `2143127cd635744e54b496a876e80be3e53bc0d1508b8885e321b2bc35d4917c`.
- Resposta CKAN original preservada por SHA-256 `c34432613da8bb8afc751530c994efad047a20c63d80affe6901510696342a58`, exatamente correspondente à proveniência da aquisição; seus contatos administrativos não são expostos pelo DTO.
- Licença declarada pelo MAPA: **CC-BY**, sem versão indicada. A página de licença referenciada, <https://opendefinition.org/licenses/cc-by/>, foi lida: permite redistribuição e reutilização com atribuição. Não se presumiu versão 4.0.
- Um único CSV integral foi adquirido após autorização: **260.600.358 bytes**, SHA-256 local `80ceb726a2f7e024e44ef9182fd0b59afeec5e66d0c740abca3a18de1f768bcd`. Aquisição: 36,53 s, pico de memória 28 MiB, sem importação ZARC nesta etapa.
- Identificador do snapshot/manifesto: `071f9ebd014d00f05de565478deee9f191dc89b2d020a448d1c61812b9d4bd4f`.
- Perfil streaming de todo o arquivo local, sem rede/banco: 1.189.856 linhas, `Cod_Munic` com 4–6 dígitos e 10 vazios; 10 nomes de município ausentes; `Cod_NM` igual a `0` em 205.294 linhas. Nenhum código foi completado com zeros ou transformado em outro significado.
- Pré-validação integral pelo parser de produção: **1.189.856 linhas / 260.600.358 bytes / SHA-256 correspondente**, em 35,17 s, pico de memória 24 MiB. Todos os cabeçalhos, campos, códigos, decêndios e EOF foram verificados, ainda sem escrita nas tabelas ZARC.

O SHA-256 verifica integridade local; não é assinatura nem checksum publicado pelo MAPA. A proveniência preserva também SHA-256 da resposta CKAN, revisão do recurso, datas originais sem fuso inferido, dicionário e licença.

### Semântica verificada, sem extrapolação

O arquivo tem BOM UTF-8, separador `;` e **55 cabeçalhos**, na ordem fixada em `ZarcRiskContract::HEADER`. São preservados os 19 campos descritivos e os 36 valores de `dec1` a `dec36`.

- `SafraIni` e `SafraFin`: anos da safra, não ano civil de uma operação.
- `geocodigo`: código IBGE textual de sete dígitos, incluindo prefixo 35/SP; `Cod_Munic` é outro código, do SICOR. Zeros são preservados.
- `Cod_Cultura`: código textual, sem conversão para número JavaScript nem equivalência com produto SICOR.
- Solo, ciclo, clima e outros manejos seguem os códigos do dicionário. Nível de manejo documentado: 1–4; o código `0` observado no CSV é preservado como **sem legenda no dicionário**, nunca inventado como “NM0” ou convertido em ausência. Nomes originais e portaria não são substituídos por interpretações.
- `Produtividade`: **classificação**, sem unidade de rendimento declarada. Não é kg/ha.
- `dec1` a `dec36`: decêndios de plantio no calendário anual; não se infere o ano civil da data.
- O dicionário **não define a legenda numérica dos valores de decêndio**. Os códigos observados `0`, `20`, `30` e `40` são retornados como strings literais, sem `%`. `interpretedRiskPercent` é sempre `null`; zero **não** é interpretado como risco zero.
- Não são avaliados elegibilidade, enquadramento, financiamento ou cobertura Proagro. A portaria e demais requisitos continuam necessários.

Não há geocodificação ou reconciliação automática de nomes com o IBGE. Município ausente na fonte permanece `null`. A seleção não agrega nem escolhe arbitrariamente entre climas, manejos, níveis ou portarias distintos.

## Persistência e limites

Uma migration, `2026_11_19_200001_create_zarc_risk_snapshots.php`, cria:

1. `zarc_risk_imports`: tentativas de staging e falhas sanitizadas.
2. `zarc_risk_rows`: todas as linhas, identificadas por tentativa e ordinal original da linha de dados (cabeçalho excluído).
3. `zarc_risk_snapshots`: apenas versões completas, imutáveis.
4. `zarc_risk_publications`: ponteiro ativo por safra, trocado na mesma transação que publica a versão.

Falha de parsing, hash, tamanho, tempo, disco ou publicação não troca o ponteiro anterior. Staging nunca é consultável pela API. Versões anteriores e fontes completas não são expurgadas. Reimportar versão já publicada não duplica linhas nem reativa uma versão antiga.

Objetos privados ficam em `storage\app\private\zarc-risks\objects`: CSV/PDF e resposta original CKAN por SHA-256, manifesto por identificador do snapshot. Recibos impedem novo download da mesma revisão/tamanho; a integridade local é conferida antes de reutilizar. Bloqueios de arquivo impedem duas aquisições/importações da mesma safra neste servidor.

Limites implementados:

- Teto aprovado explícito por execução: até 314.572.800 bytes (300 MiB); tamanho integral esperado e revisão são obrigatórios.
- Download streaming em disco, 600 s, sem redirecionamento, sem retentativa automática, sem `body()` do CSV.
- O CKAN respondeu HTTP 200 com `Content-Range` cobrindo o arquivo **inteiro**, mesmo sem requisição Range. Somente esse intervalo integral exato ou ausência do cabeçalho é aceito; 206/intervalo parcial não publica.
- Dicionário até 1 MiB e hash fixado à revisão efetivamente lida; metadados CKAN usam a infraestrutura HTTP limitada existente.
- CLI: 256 MiB e 1.800 s; parser/importação: até 3 milhões de linhas, 900 s, linha inferior a 16 KiB, lotes de 500.
- Antes da aquisição/staging e a cada 5.000 linhas: espaço livre conservador de `16 × tamanho CSV + 1 GiB`. Não é expurgo nem reserva de disco; o coordenador também deve verificar o volume MySQL.
- Campos, cabeçalhos, aspas, UTF-8, anos, códigos, 36 decêndios, EOF, tamanho, SHA-256 e quantidade inserida são verificados integralmente.
- Até 100 linhas por página, padrão 50, cursor por linha original e snapshot fixado. Não há contagem/agregação monetária nem integração com APIs comerciais.

## Publicação MySQL real verificada

Em 19/11/2026, após confirmação explícita do coordenador de que a migration `2026_11_19_200001_create_zarc_risk_snapshots.php` estava aplicada no **banco do projeto de origem** e o comando estava registrado, foi executada somente a retomada do manifesto local. Nenhuma nova aquisição HTTP foi feita.

- CLI concluída com sucesso em **132,33 s**, sob os limites existentes de memória/tempo, sem alterar configurações ou índices globais MySQL.
- Tentativa iniciada em **2026-11-19 21:54:36 UTC**; publicação/conclusão em **21:56:48 UTC**.
- Para o snapshot `071f9ebd014d00f05de565478deee9f191dc89b2d020a448d1c61812b9d4bd4f`: **uma tentativa `published`, um snapshot completo e ponteiro ativo da safra 2026**.
- Conferência integral no MySQL: **1.189.856 linhas**, ordinal mínimo 1 e máximo 1.189.856. A chave primária por tentativa/ordinal garante unicidade.
- Preservados no banco os mesmos valores observados na fonte: 205.294 linhas com `Cod_NM = 0`, 10 nomes de município ausentes e 10 códigos SICOR municipais ausentes. Comprimentos SICOR de quatro/cinco/seis dígitos: respectivamente **280 / 5.526 / 1.184.040** linhas.
- **260.600.358 bytes** e SHA-256 `80ceb726a2f7e024e44ef9182fd0b59afeec5e66d0c740abca3a18de1f768bcd` conferidos no objeto CSV e nos metadados publicados. SHA-256 do PDF e da resposta CKAN também revalidados localmente.
- A proveniência JSON no banco é exatamente igual ao manifesto imutável. Revisões, URLs, licença CC-BY e metadados foram comparados com a resposta CKAN original preservada, sem consultar novamente a fonte.

### Publicação e idempotência observadas

Às 21:54:55 UTC, havia **172.000 linhas em staging**, sem snapshot completo nem ponteiro publicado. Às 21:56:20 UTC, o serviço real de consulta retornou `snapshot_unavailable`, zero linhas e `no_published_local_snapshot`, sem expor o staging. Depois da publicação transacional, o serviço passou a retornar o snapshot completo. O rollback por falha na publicação permanece coberto pelo teste SQLite protegido.

Após todas as conferências de integridade e consultas públicas não vazias, uma única repetição controlada de `--resume` terminou em **0,408 s**: nenhuma nova tentativa, snapshot ou linha; ponteiro, proveniência e timestamps permaneceram idênticos. O CSV foi novamente validado pelo caminho de reutilização. Consultas e replay foram executados com HTTP Laravel bloqueado e **zero requisições HTTP registradas**.

Não houve erro de importação nem ciclo de reimportações. A primeira execução inline do conferidor falhou no parsing, antes de executar bootstrap ou operações de banco; um conferidor em arquivo, previamente validado com `php -l`, executou todas as conferências e o único replay. Os arquivos auxiliares de conferência foram removidos, preservando fontes, manifesto, recibos e dados publicados.

### Seleções públicas reais

Seleção conhecida não vazia: safra **2026/2027**, município IBGE **3154457**, cultura **12017100000031**, solo **12**, ciclo **22**:

- Decêndio **11**: uma linha, ordinal de origem **1**, código literal **`"20"`**.
- Decêndio **1**: a mesma linha, código literal **`"0"`**, sem interpretar risco zero.
- `interpretedRiskPercent` permaneceu `null` e `insuranceEligibilityAssessed` permaneceu `false`.

Também foram consultados no MySQL o primeiro registro com NM `0` (ordinal **349.665**) e o primeiro SICOR municipal curto (ordinal **189**, cinco dígitos), preservando os códigos textuais e a ausência de legenda.

Os DTOs reais dessas quatro consultas e da listagem ativa foram aceitos pelos leitores frontend. Somente o envelope de identidade dessa validação estrutural usou um viewer sintético em memória: nenhuma conta foi consultada, criada, alterada ou autenticada. Essa conferência não substitui a composição/autenticação HTTP real, que permanece com o coordenador. O processo de conferência teve pico de memória de 32 MiB; esse valor não é uma medição do pico do importador.

## Composição exclusiva do coordenador

Nenhum dos arquivos centrais abaixo foi alterado por esta frente.

### Rotas e limiter

No agrupamento API existente, incluir:

```php
require __DIR__.DIRECTORY_SEPARATOR.'zarc-risks.php';
```

Registrar o limiter `zarc-risks`, por exemplo no provider central:

```php
RateLimiter::for('zarc-risks', fn (Request $request) => Limit::perMinute(30)
    ->by((string) $request->user()?->getAuthIdentifier()));
```

O arquivo de rotas próprio já exige `auth:sanctum`, `EnsureExpectedSessionUser` e `EnsureAccountReady`. O controller exige conta pronta, papel de `User::VALID_ROLES` e header explícito `X-Expected-User-Id` igual ao usuário autenticado. Respostas são `private, no-store`, variando por Cookie/identidade.

Endpoints:

- `GET /api/zarc-risks`: consulta local.
- `GET /api/zarc-risks/snapshots`: lista paginada das versões publicadas; `active` distingue o ponteiro vigente.

Nenhum endpoint adquire dados na rede, agenda tarefa ou importa arquivo.

### CLI

O coordenador já registrou o comando no `AppServiceProvider`. Referência da composição central, não editada por esta frente:

```php
$this->commands([\App\Services\ZarcRisks\ZarcRiskSnapshotCommand::class]);
```

Histórico da aquisição manual autorizada; **não executar novamente para esta safra**, cuja fonte já está preservada e publicada:

```powershell
php -d memory_limit=256M artisan zarc-risks:acquire 2026 --approve-bytes=314572800 --expected-bytes=260600358 --revision=99a2136c-5c3d-48e4-8cb9-22dfa4afefd6 --download-only
```

`--download-only` não importa tabelas ZARC nem publica. A consulta de catálogo reutiliza a infraestrutura de cache público existente. Sem essa flag, uma aquisição aprovada é seguida de importação.

Retomada local **já executada**, após aplicação do schema e sinal explícito do coordenador, sem rede. Sua repetição controlada também já foi verificada como idempotente:

```powershell
php -d memory_limit=256M artisan zarc-risks:acquire --resume=071f9ebd014d00f05de565478deee9f191dc89b2d020a448d1c61812b9d4bd4f
```

Sem nova variável de ambiente, configuração de integração, dependência ou agendamento.

### Inventário de retenção

Categorias/holds centrais permanecem de responsabilidade do coordenador; esta frente não os registrou nem alterou. Referências para composição:

- Tabelas `zarc_risk_imports`, `zarc_risk_rows`, `zarc_risk_snapshots`, `zarc_risk_publications`.
- Raiz privada `storage\app\private\zarc-risks`, com `objects` (CSV, PDF, manifesto e evidência CKAN), `receipts` e `locks`.
- Fontes e versões publicadas/históricas são públicas e compartilhadas entre os leitores autorizados, não pertencem a uma conta individual e não têm TTL/expurgo automático.
- Objetos referenciados por versões preservadas não devem ser incluídos em limpeza de cache ou retenção por usuário. Somente arquivos `.part` da própria transferência fracassada são removidos pelo downloader.

### Frontend existente, sem segundo fluxo

O antigo `ZarcOfficialPanel` apontava para `/api/proagro/zarc/official`, sem backend, migration ou CLI correspondente no Laravel atual. Seu export existente agora encaminha para **`ZarcRiskPanel`** em `src\sections\project-guide\zarc-risk-panel.tsx`. Assim, `IntegrationStatusPanel` continua usando a mesma entrada, sem editar sua composição nem habilitar o simulador fictício.

No item ZARC do catálogo central de integrações, o coordenador deve anunciar `localOfficialAvailable: true` e descrever o alcance local real. O catálogo público continua sendo apenas metadados e não deve ser confundido com esta consulta local.

O painel é manual, autenticado e limitado aos papéis existentes. Não busca ao montar; cancela ao editar seleção/desmontar e descarta respostas tardias. Troca de usuário/papel remonta o estado. Próximas páginas enviam o ID imutável recebido na primeira página.

## DTO

Tipos exportados por `zarc-risk-state.ts`:

- `ZarcRiskViewer`
- `ZarcRiskSelection`
- `ZarcRiskSnapshotSelection`
- `ZarcRiskSnapshot`
- `ZarcRiskQueryResult`
- `ZarcRiskSnapshotsResult`

Seleção de consulta:

```text
seasonStart: integer; snapshotId: SHA-256 | null;
municipalityCode: IBGE string(7); cropCode: numeric string(1..20);
soilCode, cycleCode: dictionary strings; decendio: integer(1..36);
climateCode, managementCode, managementLevelCode: dictionary string | null;
afterRow: integer >= 0 (default 0); limit: integer(1..100, default 50).
```

Parâmetros desconhecidos, compostos, duplicados ou corpo com dados são rejeitados. Não são aceitos URLs, nomes de cliente, CPF, contratos ou geometrias.

Envelope `zarc-risks/query/1`:

```text
viewer, selection, queriedAt, period, limits, limitations,
status: records | no_data | snapshot_unavailable,
snapshot: immutable description + full source provenance | null,
rows: sourceRow + all descriptive fields + periodValues[36]
      + selectedPeriodValue:string + interpretedRiskPercent:null,
absenceReason: null | no_published_local_snapshot
             | selection_not_present_in_snapshot | no_more_rows_in_snapshot,
pagination: { limit, hasMore, nextAfterRow }.
```

`snapshot_unavailable` não é lista oficial vazia. `no_data` não é risco zero. Um `snapshotId` inexistente/da safra errada retorna 404, sem troca silenciosa de versão. Erros locais são 503, sem payload parcial ou exposição do erro SQL. Erros têm schema `zarc-risks/error/1`.

Lista `zarc-risks/snapshots/1`: seleção `{ seasonStart|null, afterId|null, limit }`, `snapshots`, `status: ready|no_published_snapshots|not_initialized` e paginação `{ limit, hasMore, nextAfterId }`.

Os leitores frontend verificam identidade/papel, seleção inteira, códigos, proveniência/URLs fixas, legenda não interpretada, datas, ordenação/cursor, snapshot e coerência de cada linha/decêndio. Resposta de outro usuário ou outra seleção é recusada.

## Validação focada

Testes/análises isolados abaixo executados sem aplicar migration MySQL, sem build/suíte global e sem reinstalar dependências. A conferência operacional MySQL real está registrada separadamente acima:

- `tests\Feature\ZarcRiskTest.php`: SQLite `:memory:` e cache `array`, com bloqueio antes de `RefreshDatabase`; 9 testes, 182 assertions.
- `node --test tests\zarc-risk.test.mjs tests\zarc-official-state.test.mjs`: 7 testes.
- Pint apenas diretório/arquivos próprios.
- ESLint apenas `zarc-risk-state.ts`, `zarc-risk-panel.tsx` e wrapper `zarc-official-panel.tsx`.
- Diagnósticos TypeScript direcionados aos mesmos três arquivos: zero.

Casos incluem linha oficial mínima atribuída ao MAPA, fixtures explicitamente sintéticas, staging incompleto/tardio, truncamento, rollback real de publicação SQLite, identidade/permissão, código IBGE SP, SICOR municipal de tamanho variável, NM `0` sem legenda, filtros/decêndio, nenhuma rede em consultas, versões históricas, paginação fixada, recibos sem segundo download, integridade local corrompida e replay idempotente.

## Situação da entrega

**Snapshot oficial integral publicado e verificado no banco do projeto de origem**, sem novo download: 1.189.856 linhas, tamanho/hash/proveniência conferidos, consultas públicas não vazias e replay idempotente sem duplicação ou troca de ponteiro. A migration real foi aplicada exclusivamente pelo coordenador; esta frente executou apenas a retomada local autorizada e sua conferência. Fontes, dicionário, resposta CKAN, manifesto e recibos privados permanecem preservados, sem expurgo de tentativas/versões.

Composição final de rotas, limiter, catálogo, UI e inventário central de retenção continua exclusivamente com o coordenador. Não há nova variável de ambiente, dependência, agendamento ou integração comercial.
