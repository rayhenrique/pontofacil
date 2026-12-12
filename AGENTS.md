# PontoFácil

## Escopo e arquitetura

- **Diretriz estratégica (fase atual):** O PontoFácil prioriza atualmente o controle de frequência da administração pública municipal, incluindo servidores administrativos e profissionais de saúde. A evolução, certificação, homologação e implantação de AEJ, ICP-Brasil e conformidade fiscal REP-P/PTRP ficam reservadas para fase futura. Preserve as implementações fiscais existentes e sua integridade, sem expandi-las nesta fase. Priorize simplicidade operacional, regimes funcionais municipais, jornadas, escalas, ocorrências, apuração, relatórios, segurança e LGPD. Não presuma dispensa de obrigações legais pelo simples fato de o contratante ser um município.
- Investigue somente os arquivos relevantes à tarefa. Confira arquivos vizinhos para seguir estrutura, nomes e padrões existentes.
- Se `.ai/rules` existir, antes de planejar ou editar, leia `.ai/rules/index.md` e todas as regras aplicáveis aos caminhos em escopo. Busque também por termos da tarefa com `rg -in '<termo>' .ai/rules`.
- Preserve a stack do projeto: PHP 8.5, Laravel 13, Eloquent, Livewire 4, Blade, Alpine.js, Tailwind CSS 4 e Vite 8.
- Preserve a arquitetura single-tenant: uma empresa por instalação, com banco, arquivos e configuração próprios. Matriz e filiais são estabelecimentos da mesma empresa.
- Reutilize services e actions de `app/Domain`, models de `app/Models`, policies e componentes Blade/Livewire de `resources/views/components`.
- Preserve as convenções de cada domínio. Evite abstrações e refatorações desnecessárias. Novas pastas de base e mudanças de dependências exigem autorização.
- Confirme a versão antes de usar APIs de pacotes: `composer show --direct` ou `composer show <pacote>` para PHP, `package.json` e `package-lock.json` para JavaScript.
- Crie arquivos de documentação somente quando solicitado.

## Regras de negócio e integridade

- Altere regras de negócio somente com autorização explícita.
- Preserve os fluxos do REP-P e do PTRP. Mantenha as marcações originais de `punch_events` imutáveis e registre correções pelo fluxo de tratamento do PTRP.
- Preserve a sequência de NSR por estabelecimento, sua geração transacional, o histórico imutável do ARP e as trilhas de auditoria.
- Respeite as permissões e o escopo de acesso por perfil, setor e vínculo. Valide e autorize no servidor, inclusive nas ações Livewire.
- Respeite o bloqueio e os snapshots das competências fechadas. Use o fluxo autorizado e auditado de reabertura quando aplicável e preserve a integridade histórica.
- Quando precisar mudar o esquema, crie migrations não destrutivas que preservem os dados existentes.

## Implementação

- Priorize interfaces simples, responsivas e consistentes com os componentes e layouts existentes. Mantenha o estado de negócio no servidor e use Alpine.js para interações locais.
- Evite N+1, consultas redundantes e carregamento excessivo. Carregue relações e colunas conforme a necessidade do fluxo.
- Use nomes descritivos, chaves em estruturas de controle, parâmetros e retornos tipados e casos de enum em TitleCase.
- Use promoção de propriedades no construtor. Evite construtores vazios, salvo se privados. Prefira PHPDoc e documente o formato de arrays com array shapes. Reserve comentários internos para lógica excepcionalmente complexa.
- Use `php artisan make:* --no-interaction` com as opções adequadas, inclusive `make:class` para classes genéricas. Ao criar models, inclua factories e seeders úteis e consulte o usuário sobre outros artefatos associados.
- Use rotas nomeadas e `route()` para gerar links. Em APIs, prefira Eloquent API Resources e versionamento, seguindo a convenção das rotas existentes quando houver diferença.
- Execute Artisan diretamente, sempre com `--no-interaction`. Consulte `php artisan list` e `php artisan <comando> --help` para opções.
- Inspecione rotas com `php artisan route:list` e filtre com `--method`, `--name`, `--path`, `--except-vendor` ou `--only-vendor`. Consulte configuração com `php artisan config:show <chave>` ou em `config/`.
- Prefira testes e comandos Artisan existentes para verificação. Se precisar depurar com Tinker, use `php artisan tinker --no-interaction --execute '...'` com aspas simples no argumento. Criação de registros via Tinker exige autorização.

## Instalação local e build

- Use PHP 8.5, Composer 2 e Node.js 22.12 ou superior com npm. Habilite a extensão PDO do banco local e `pdo_sqlite` para os testes.
- Para preparar um ambiente local novo, use `composer setup`. O script instala dependências, copia `.env.example` se necessário, gera a chave, aplica migrations com `--force` e compila os assets. Confira o banco local antes de executar. Preserve a `APP_KEY` de ambientes existentes.
- Para instalação manual, execute `composer install` e `npm install --ignore-scripts`. Crie `.env` a partir de `.env.example` se ainda não existir e configure um banco local. Para SQLite, aponte para um arquivo local. Gere a chave inicial com `php artisan key:generate --no-interaction` e aplique `php artisan migrate --no-interaction`.
- Para popular um banco local de desenvolvimento, o README documenta `php artisan migrate --seed --no-interaction`.
- Compile os assets com `npm run build`. Em desenvolvimento, use `composer run dev` ou execute `php artisan serve --no-interaction` e `npm run dev` em terminais separados.
- Se a interface não refletir as alterações ou o manifesto do Vite estiver ausente, rode `npm run build` ou use o servidor de desenvolvimento.

## Testes e entrega

- Adicione ou atualize testes de regressão para mudanças funcionais. Cubra o comportamento alterado e os modos de falha relevantes. Mudanças apenas de texto, estilo ou layout dispensam testes novos.
- Leia a skill `testing-best-practices` antes de escrever testes. Use `php artisan make:test --phpunit NomeDoTeste --no-interaction`, sem prefixar o diretório da suíte. Prefira testes de feature e acrescente `--unit` para testes unitários.
- Use factories e seus estados disponíveis para dados de teste. Siga a convenção dos testes vizinhos para Faker. Evite scripts avulsos de verificação quando há cobertura por testes.
- Suíte completa: `composer test` (limpa o cache de configuração antes de rodar) ou `php artisan test --no-interaction`. O `phpunit.xml` configura SQLite em memória.
- Rode o menor conjunto que cobre a alteração e repita após ajustes: `php artisan test --compact --no-interaction tests/Feature/NomeDoTeste.php` ou use `--filter=nomeDoTeste`. `vendor/bin/phpunit` também aceita arquivo e `--filter`.
- Aplique a formatação aos arquivos modificados. Para PHP, rode `vendor/bin/pint --dirty --format agent` antes de concluir. Use o Pint em modo de correção.
- Deploy, resets destrutivos e alterações em produção exigem autorização explícita. Siga o guia de deploy do projeto quando autorizado. Laravel Cloud é uma opção de hospedagem Laravel.
- Crie commits ou tags somente quando solicitado.
- Na resposta final, informe de forma breve os arquivos alterados, os testes executados, os riscos e as pendências. Não reproduza o código completo.
