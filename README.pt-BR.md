# WP OpenSpeed

**WordPress rápido sem aumentar a superfície de ataque.** O WP OpenSpeed adia o JavaScript até a primeira interação,
faz o carregamento tardio (lazy load) de imagens, iframes e fundos, dá prioridade à imagem principal (LCP) e opera um
**cache de página no nginx**: limpar, renovar ao salvar e pré-carregar tudo. Código aberto (GPL-2.0-or-later), em
inglês e português do Brasil.

[Read in English](README.md)

## Por quê

Velocidade não é luxo: site lento perde cliente. Mesmo assim, o caminho comum para deixar o WordPress rápido é uma
**assinatura anual** de um plugin premium fechado. E a história costuma terminar assim:

1. **A licença vence**: o cartão mudou, o orçamento apertou ou alguém esqueceu.
2. **As atualizações param, em silêncio.** O painel deixa de oferecer versões novas e ninguém percebe o atraso.
3. **Sai uma vulnerabilidade** na versão que ainda está rodando, e a correção fica atrás do pagamento.
4. **O site fica exposto**, muitas vezes pelos próprios recursos "espertos" do plugin: rotas públicas, downloads
   remotos, arquivos gravados dentro do site.

A sua velocidade não deveria depender de uma data de renovação, e a sua segurança nunca deveria depender de um cartão
de crédito.

**O WP OpenSpeed é a alternativa:** gratuito para sempre, aberto para auditoria, pequeno o bastante para ler numa
tarde e construído em conjunto por quem usa. É um projeto colaborativo: issues, ideias, traduções e pull requests são
bem-vindos.

Regra de desenho:

> **Nenhuma rota pública, nenhuma action AJAX, nenhum download, nenhum código gravado em disco.**

- O cache de página fica no **nginx** (`fastcgi_cache`), fora do PHP. O WordPress nunca grava arquivos HTML.
- Uma página do cache só é renovada com um **cabeçalho secreto** que o nginx confere e tira antes do PHP.
- A renovação geral é um **arquivo de pedido** que uma tarefa do servidor (timer do systemd) atende.
- O painel usa `admin-post.php` com nonce e só `manage_options`.

## Recursos

| | |
|---|---|
| **Adiar o JavaScript** | Os scripts elegíveis esperam o primeiro evento de teclado, mouse, toque ou rolagem. O carregador preserva os eventos dos scripts e executa os ouvintes de `DOMContentLoaded`, `load` e `ready` do jQuery. Gerenciadores de tags (GTM, gtag) rodam por último. O padrão mantém o jQuery e dependências selecionadas sem atraso. Nas páginas com módulo inline executável, o navegador controla a execução de todos os scripts para preservar a ordem das dependências. |
| **Menu móvel do Elementor Pro** | Com o adiamento ligado, o cabeçalho clássico horizontal e esticado compatível aceita o primeiro toque e o teclado enquanto o widget carrega. Os links originais permanecem num `details` se o JavaScript estiver indisponível. A adaptação exige a estrutura reconhecida de `nav-menu.default` no cabeçalho e o script adiado de handlers. Teste menus personalizados e outros widgets separadamente. |
| **Carregamento tardio** | `loading="lazy"` nativo para imagens e iframes, e IntersectionObserver para `background-image` inline. As duas primeiras imagens, iframes ocultos (como o `<noscript>` do GTM), `skip-lazy`/`no-lazy` e as suas exclusões carregam normalmente. |
| **Prioridade do LCP** | A primeira imagem recebe `fetchpriority="high"`. Em `<picture>` com uma condição de mídia simples, a pré-carga preserva as opções de imagem e os tamanhos responsivos. Quando as fontes podem se sobrepor, o navegador escolhe a imagem sem pré-carga. |
| **Limpeza** | Tira o script de emoji e a dica de DNS dele. O Heartbeat fica desligado para visitantes e a cada 60 s no painel. |
| **Cache de página no nginx** | 10 h para páginas (10 min para 404/410). Nunca entra no cache: usuário logado, envio de formulário, URL com `?`, `/wp-admin`, login, API REST, XML-RPC, cron, feeds e carrinho, checkout e conta do WooCommerce. |
| **CSS e JS minificados** | O esbuild (um parser de verdade) gera cópias dos CSS/JS do tema, dos plugins e do núcleo no servidor, fora do PHP-FPM, com um usuário sem privilégio (ou, no Docker, num container descartável sem rede). Cada cópia tem o hash do conteúdo no nome e as versões antigas ficam 48 h, então página em cache nunca aponta para arquivo sumido ou diferente. A cópia só é usada enquanto bate byte a byte com o original; arquivos `.min`, SRI, módulos e scripts que calculam o próprio endereço ficam com o original. |
| **CSS crítico** | Em cada página, as regras de CSS que a primeira tela usa (celular e computador, antes de qualquer interação) vão dentro do HTML, e as folhas completas carregam sem bloquear, no lugar original (a cascata não muda; `<noscript>` de reserva). Medido num navegador de verdade no servidor, num container descartável sem acesso à internet, nunca no PHP. A página só o recebe enquanto é exatamente a página medida: o conteúdo de cada folha e de cada script que roda cedo e o HTML inteiro entram numa assinatura, e qualquer mudança serve o CSS completo e pede uma nova medição. Páginas com CSS que não dá para conferir (servido pelo PHP, de terceiros, `@import`) ficam como estão. |
| **Pré-carga de fontes** | Opcional. As fontes da web que desenham a primeira tela, medidas no servidor junto com o CSS crítico (no máximo as 2 de maior área), pré-carregadas no começo do `<head>`, para o texto não pular quando a fonte chega. Só arquivo que existe no disco; a pré-carga antiga equivalente é trocada, a condicional fica. |
| **Medidas das imagens** | Opcional. Uma `<img>` sem `width`/`height` recebe as medidas do arquivo no disco (a outra pela proporção, quando só uma está lá), e a página não pula quando a imagem chega. Só arquivos do próprio site; imagens externas, SVG, com lazyload por JS e `<picture>` com direção de arte ficam como estão. Precisa de `height: auto` nas imagens no tema (a maioria tem). |
| **Fundos pela medição** | O gerador opcional do servidor identifica os fundos inline da primeira tela do celular ou computador, inclusive em páginas com apenas CSS inline. Os demais aguardam o carregador do lazyload. Se uma folha de terceiros impedir a verificação, faltar uma medição ou a página mudar, os dois primeiros carregam normalmente. |
| **Só o CSS usado** | Opcional, com a geração do CSS crítico. As folhas que o CSS crítico adia viram cópias só com as regras que a página usa (seletor que atinge algum elemento da página inteira, ou cujas classes aparecem todas na página ou nos scripts dela); cópias iguais são compartilhadas entre páginas. Mudanças nos scripts adiados ou nos arquivos locais deles invalidam as folhas reduzidas. Se um script não puder ser verificado, a página mantém as folhas completas. Use "Sempre manter no CSS usado" para classes construídas dinamicamente (padrão `recaptcha`). Precisa do location `/openspeed-used/` do snippet do nginx. Desligado por padrão: num site em que o CSS crítico já adia todas as folhas, economizou 11-23 KB por página e não mudou FCP, LCP nem TBT; meça no seu. |
| **Pré-carregar o link** | Opcional. Com o mouse parado num link do site (65 ms) ou no toque, a página do link é pré-carregada (`<link rel=prefetch>`, uma vez por endereço, até 20 por página): a próxima abre mais rápido. Fora: outros sites, links com query, admin/login/logout, feed, arquivos, carrinho/checkout/conta, outra aba, download e `data-openspeed-noprefetch`; nada com economia de dados ou 2G. |
| **Pré-conexão** | Opcional, usando o gerador no servidor. Funciona também com CSS inline ou de terceiros. O gerador anota os domínios de fora que a página pede antes da interação (fontes, imagens...); até 4 ganham um `<link rel=preconnect>` logo depois do `<meta charset>` (`crossorigin` nos de fonte), pulando os que a página já pré-conecta. |
| **Renovação geral confiável** | Só conta como concluída quando todas as páginas da lista responderam, pelo menos uma página HTML voltou com 200 e nenhuma resposta veio do cache antigo (segredo errado é detectado). Senão, fica pendente e é repetida depois de 1, 5, 15 e 60 minutos, no máximo cinco vezes por ciclo de 8 horas; um pedido novo do WordPress ganha mais uma tentativa. Rodadas interrompidas são detectadas. O painel mostra o motivo. |
| **Renovação ao salvar** | Salvar um post renova na hora a página dele, a inicial, a do blog, as categorias e tags e os sitemaps. Mudanças em menus, templates do Elementor, tema e Personalizar pedem uma renovação geral. |
| **Painel** | Estado do cache, última renovação geral, lista de conferência da configuração do servidor, limpar e pré-carregar, renovar uma URL, regenerar o CSS do Elementor sem apagar arquivos, limpar o cache de objetos, prévia otimizada, opções e exclusões. Menu **Cache** na barra de administração e link **Renovar cache** na lista de posts. |
| **Redes de segurança** | Se uma otimização falhar (limite do PCRE, exceção), sai o HTML original. `OPENSPEED_DISABLE` desliga todas as otimizações. `?openspeed-off=1` mostra uma página sem otimização. |

O prefetch exclui os caminhos configurados para login e para as páginas do WooCommerce, inclusive seus subcaminhos. Para acrescentar rotas, adicione-as à lista recebida pelo filtro `openspeed_prefetch_excluded_paths`. Para CSP estrita, forneça o nonce do site pelo filtro `openspeed_prefetch_nonce` e sirva o cabeçalho CSP correspondente ao HTML em cache. Em HTTP sem Web Crypto, quando existem exclusões personalizadas o prefetch se limita aos caminhos conferidos no HTML pelo servidor.

## Instalação

### 1. O plugin (qualquer servidor)

Copie `plugin/wp-openspeed` para `wp-content/plugins/` e ative. As otimizações de HTML começam na hora. O menu **WP
OpenSpeed** tem o cartão **Configuração do servidor**, que mostra o que está funcionando.

### 2. O cache de página (nginx)

Atualize os arquivos `wp-openspeed-http.conf` e `wp-openspeed-php.conf` juntos. HEAD lê a entrada de GET e não grava no cache. Até o primeiro GET, consultas HEAD com cache frio chegam ao PHP. Após a atualização, verifique uma edição na mesma URL e confira se os dois métodos mostram os cabeçalhos atualizados.

1. Copie `server/nginx/wp-openspeed-*.conf` para `/etc/nginx/wp-openspeed/`.
2. Inclua os arquivos:
   - no `http {}`, antes dos sites: `include /etc/nginx/wp-openspeed/wp-openspeed-http.conf;`
   - no `server {}` do WordPress: `include /etc/nginx/wp-openspeed/wp-openspeed-server.conf;`
   - no bloco `location ~ \.php$`, depois de `include fastcgi_params;`:
     `include /etc/nginx/wp-openspeed/wp-openspeed-php.conf;`

   O `server/nginx/example-site.conf` mostra um bloco `server` completo.
3. Crie o segredo de renovação: `sudo server/bin/wp-openspeed-secret`. Ele grava estes dois arquivos, legíveis só
   pelo root, e mostra a linha para o `wp-config.php`:
   - `/etc/nginx/wp-openspeed/refresh-secret.map` (lido pelo nginx)
   - `/etc/wp-openspeed/refresh-secret` (lido pela tarefa de pré-carga)
4. `nginx -t && nginx -s reload` e depois, no `wp-config.php`:

   ```php
   define('OPENSPEED_REFRESH_SECRET', '...');               // mostrado pelo wp-openspeed-secret
   define('OPENSPEED_REFRESH_BASE', 'http://127.0.0.1');    // por onde o PHP chega ao nginx (Docker: http://nginx)
   ```

Atenção: um `add_header` dentro de um `location` faz o nginx ignorar os `add_header` do bloco `server`. Se você
define cabeçalhos de segurança no `server`, repita-os no location do PHP.

Mantenha os três arquivos do nginx atualizados mesmo com a Cloudflare desligada. Ao retirar um post, trocar seu
endereço ou alterar os arquivos de categorias, o nginx passa a usar uma nova chave baseada no ETag de
`uploads/wp-openspeed/edge-epoch`. O PHP precisa gravar nessa pasta e o nginx precisa ler o arquivo. Se o painel
avisar de falha na invalidação, confira as permissões e os três arquivos de configuração. Verifique o endereço
antigo com GET e HEAD anônimos antes de confiar no cache.

### 3. A tarefa de pré-carga (systemd)

```sh
sudo install -m 755 server/bin/wp-openspeed-preload /usr/local/bin/
sudo install -d /etc/wp-openspeed
sudo cp server/wp-openspeed-preload.conf.example /etc/wp-openspeed/preload.conf   # ajuste SITE_URL e QUEUE_DIR
sudo cp server/systemd/wp-openspeed-*.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now wp-openspeed-preload.timer wp-openspeed-queue.timer
```

- `wp-openspeed-preload.timer`: renova todas as URLs do sitemap a cada 8 horas.
- `wp-openspeed-queue.timer`: a cada minuto, atende os pedidos feitos no WordPress (botões do painel, menus,
  templates) e repete uma renovação que não terminou.
- A tarefa lê o `sitemap_index.xml` (Yoast SEO, Rank Math) ou o `wp-sitemap.xml` (núcleo).
- `MAX_URLS` limita o número de URLs renovadas por lote (5.000 por padrão). O temporizador da fila
  retoma as URLs restantes até concluir a tarefa.
- Roda como root e precisa de `bash`, `curl`, `flock` e `setpriv` (util-linux).
- Nunca grava na árvore do WordPress: o arquivo de pedido é lido e apagado **como o usuário do servidor web**
  (`WEB_USER`), e o estado da tarefa vai para `/var/lib/wp-openspeed/status` (só o root grava; o WordPress lê). Se o
  PHP tiver `open_basedir`, inclua `/var/lib/wp-openspeed` nele.

**Docker:** quando o nginx só é alcançável pela rede do Docker, defina `DOCKER_CONTAINER` com o container do nginx
(ele precisa ter `curl`). Defina `WP_CONTAINER` com o container do WordPress: o pedido passa a ser lido dentro dele,
com `docker exec -u WEB_USER`, e `QUEUE_DIR` é o caminho dentro desse container. Monte `/var/lib/wp-openspeed` só
leitura nos containers do WordPress e do nginx, no mesmo caminho.

O segredo nunca vai para a linha de comando: a tarefa o passa pela entrada padrão e o curl lê o cabeçalho de um
arquivo temporário privado.

### 4. CSS e JS minificados (opcional)

```sh
sudo install -m 755 server/bin/wp-openspeed-minify /usr/local/bin/
sudo install -d /usr/local/lib/wp-openspeed && sudo cp server/lib/wp-openspeed-minify.php /usr/local/lib/wp-openspeed/
# esbuild 0.28.2 para linux-x64 (pacote npm @esbuild/linux-x64); o sha256 é conferido na instalação
curl -fsSL https://registry.npmjs.org/@esbuild/linux-x64/-/linux-x64-0.28.2.tgz | tar -xzO package/bin/esbuild > /tmp/esbuild
sudo wp-openspeed-minify install /tmp/esbuild /usr/local/lib/wp-openspeed/wp-openspeed-minify.php
sudo wp-openspeed-minify prepare
```

- O `prepare` cria `/var/lib/wp-openspeed` (root 755), com `public/` e `manifest/` do usuário do minificador e
  `status/` do root. Pode rodar de novo sem problema.
- **Modo servidor** (sem `WP_CONTAINER`): o php-cli roda como o usuário de sistema `wp-openspeed-min`, criado pelo
  `prepare`, que precisa ler os arquivos do site e não consegue gravá-los.
- **Modo Docker** (com `WP_CONTAINER`): cada rodada usa um container descartável feito da imagem do WordPress, com
  `MIN_UID` (64990 por padrão; o `prepare` recusa um uid que seja de alguma conta do servidor), sem rede, sem
  capacidades, com o sistema de arquivos só leitura e o site montado só leitura.
- A tarefa de pré-carga o chama antes e depois de cada renovação geral. Se falhar, o site segue com os originais, o
  painel avisa e ele é tentado de novo a cada 10 minutos.
- No painel, ligue **Minificar CSS** e **Minificar JavaScript**. Outro build do esbuild (arm64): defina
  `ESBUILD_SHA256` no `preload.conf`.
- WordPress em subpasta fica com os originais (só a raiz do domínio é suportada).

### 5. CSS crítico (opcional, precisa de Docker)

```sh
sudo install -m 755 server/bin/wp-openspeed-critical /usr/local/bin/
sudo wp-openspeed-critical build /caminho/para/WPOpenSpeed/server/critical   # imagem wp-openspeed-critical:<hash>, cerca de 1 GB
sudo wp-openspeed-critical prepare                                           # DATA_DIR/critical, do CRITICAL_UID
```

- O gerador é Node, postcss, esbuild e o Chromium do Debian, fixados em `server/critical` (imagem base por digest,
  `package-lock.json`, esbuild por sha256). Quando o Debian tirar o build fixado do Chromium, rode o `build` com
  `CHROMIUM_VERSION=<versão atual>`.
- O gerador roda em um contêiner temporário. Para manter a imagem, configure a limpeza agendada do Docker
  para excluir o rótulo `wp-openspeed.keep=1` com `--filter "label!=wp-openspeed.keep=1"`.
  O rótulo sozinho não impede a remoção. Se a limpeza do Coolify preserva imagens com `coolify.managed=true`,
  defina `CRITICAL_COOLIFY=1` no `preload.conf` antes de construir. O padrão é 0. Reconstrua a imagem ao mudar
  essa opção e mantenha o valor para a recuperação automática. Cada opção gera uma tag diferente.
- `wp-openspeed-critical ready` confere a imagem local e as permissões de saída. O código 0 indica que o
  gerador está pronto, 1 indica que nenhuma imagem foi configurada e 2 indica que a instalação precisa de
  reparo. Para recuperar uma imagem removida pelo Docker, defina
  `CRITICAL_SOURCE=/caminho/para/WPOpenSpeed/server/critical` em `preload.conf`. Use uma pasta confiável e
  a mesma configuração de `CHROMIUM_VERSION` da construção original. O gerador tenta reconstruir a imagem
  uma vez por hora se o hash da fonte coincidir com a tag instalada. Registra um alerta após três falhas
  consecutivas e um aviso de recuperação quando a geração volta a funcionar.
- O gerador salva o progresso antes de atingir `CRITICAL_TIMEOUT` (2.400 segundos por padrão). Você também
  pode limitar as páginas por lote com `CRITICAL_BATCH_SIZE`. O código 4 orienta a pré-carga a retomar
  o trabalho na próxima execução do temporizador da fila, sem alerta de erro. Uma mudança na lista de
  páginas ou no gerador reinicia a rodada. A limpeza de órfãos exige uma rodada completa e bem-sucedida
  com o sitemap e todos os mapas filhos válidos.
- Cada rodada é um container descartável: uid próprio (`CRITICAL_UID`, 64991 por padrão, nunca uma conta do
  servidor), sem capacidades, sistema de arquivos só leitura, 1 CPU e 1,2 GB de memória, só o `DATA_DIR` montado. Ele
  pede ao nginx cada página do sitemap (um pedido com query a cada 700 ms, repetido em 429/5xx) e serve o Chromium só
  com essas respostas: o Chromium tem um proxy inexistente e qualquer outro endereço é abortado.
- Rede: com `DOCKER_CONTAINER` (nginx no Docker) ele entra no namespace de rede do nginx; com o nginx no host, usa a
  rede do host para chegar ao `ORIGIN`; `CRITICAL_NETWORK` e `CRITICAL_ORIGIN` escolhem outra rede Docker.
- A tarefa de pré-carga o roda depois das cópias minificadas e antes de cada renovação geral, para as páginas
  renovadas já saírem com ele. Só as páginas cuja assinatura mudou são medidas de novo. Falha nunca impede a
  renovação: essas páginas ficam com o CSS completo, o painel avisa e ele é tentado de novo a cada 30 minutos.
- Página cujo CSS crítico não bate mais (conteúdo editado, folha alterada) sai com o CSS completo e fica registrada; a
  tarefa de pré-carga transforma esses registros numa renovação geral, no máximo uma vez a cada `CRITICAL_INTERVAL`
  (30 min).
- No painel, ligue **CSS crítico**. Páginas podem ser excluídas pelo caminho, e uma folha específica com
  `data-openspeed-nocritical`. Medido num site Elementor em produção: First e Largest Contentful Paint cerca de 16%
  mais rápidos no Lighthouse de celular com rede e CPU limitadas, com a primeira tela idêntica pixel a pixel.
- WordPress em subpasta fica com o CSS completo (só a raiz do domínio é suportada).

### 6. Cache do HTML na Cloudflare (opcional)

Opcional e desligado por padrão. O navegador recebe `max-age=0`. O nginx mantém seu cache e repassa o TTL da borda
em `s-maxage` e `Cloudflare-CDN-Cache-Control`. O padrão é 30 dias (60–2.592.000 segundos). HTML que cita cópias
minificadas ou CSS usado tem limite de 24 h, porque os arquivos podem ser removidos depois de 48 h.

1. Instale os snippets nginx atualizados (módulo `http_auth_request`). PHP e nginx precisam compartilhar os uploads.
   Se o caminho mudar, ajuste a pasta privada e a URI de `auth_request`. Confira o WP-Cron e use o hostname canônico
   do WordPress em HTTPS, com redirecionamento de HTTP e aliases.
2. Em **Caching → Cache Rules → Create rule → Edit expression**, crie a regra abaixo e substitua o hostname.
   Use **Eligible for cache** e **Edge TTL → Use cache-control header if present, bypass cache if not**. Use
   **Browser TTL → Respect origin**, com a chave de cache padrão e sem forçar TTL por código de status.

```text
(http.host eq "www.example.com" and ssl
  and lower(http.request.uri.path.extension) in {"" "html" "htm"})
```

3. Cadastre a regra abaixo depois da regra HTML e de qualquer **Cache Everything**, com **Bypass cache**. Acrescente
   os caminhos reais de login renomeado, carrinho, checkout e conta, além de rotas personalizadas. Ela cobre todos os
   cookies, incluindo `wordpress_logged_in_*`, `wp-postpass_*`, `comment_author_*`, `woocommerce_*`,
   `wp_woocommerce_session_*` e sessão. Cobre todas as queries, inclusive `?s=`, `preview=` e `rest_route=`.

```text
(http.host eq "www.example.com" and (
  http.request.uri.path wildcard "*/wp-admin"
  or http.request.uri.path wildcard "*/wp-admin/*"
  or http.request.uri.path wildcard "*/wp-login.php*"
  or http.request.uri.path wildcard "*/wp-json"
  or http.request.uri.path wildcard "*/wp-json/*"
  or http.request.uri.path wildcard "*/xmlrpc.php*"
  or http.request.uri.path wildcard "*/wp-cron.php*"
  or http.request.uri.path wildcard "*/feed"
  or http.request.uri.path wildcard "*/feed/*"
  or http.request.uri.path wildcard "*/cart"
  or http.request.uri.path wildcard "*/cart/*"
  or http.request.uri.path wildcard "*/checkout"
  or http.request.uri.path wildcard "*/checkout/*"
  or http.request.uri.path wildcard "*/my-account"
  or http.request.uri.path wildcard "*/my-account/*"
  or (
    lower(http.request.uri.path.extension) in {"" "html" "htm" "php"}
    and (
      not ssl
      or http.request.uri.query ne ""
      or http.cookie ne ""
      or has_key(http.request.headers, "authorization")
      or has_key(http.request.headers, "origin")
      or has_key(http.request.headers, "range")
      or has_key(http.request.headers, "x-http-method-override")
      or has_key(http.request.headers, "x-http-method")
      or has_key(http.request.headers, "x-method-override")
      or has_key(http.request.headers, "x-forwarded-host")
      or has_key(http.request.headers, "x-host")
      or has_key(http.request.headers, "x-forwarded-scheme")
      or has_key(http.request.headers, "x-original-url")
      or has_key(http.request.headers, "x-rewrite-url")
      or has_key(http.request.headers, "forwarded")
    )
  )
))
```

4. Crie um token com **Zone → Cache Purge → Purge**, **Include → Specific zone**, apenas nesta zona. Configure
   `OPENSPEED_CF_TOKEN` como constante no `wp-config.php` ou como variável de ambiente do container do PHP
   (ex.: Docker ou Coolify); a constante tem prioridade. Informe o ID da
   zona e o TTL no painel e ligue a opção. O plugin nunca edita regras da Cloudflare. [Regras](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/),
   [permissão](https://developers.cloudflare.com/cache/guides/invalidate-cache/),
   [purge por URL](https://developers.cloudflare.com/cache/how-to/purge-cache/purge-by-single-file/).

A borda recebe apenas HTML público canônico, completo e com 200 em GET/HEAD sem cookies ou autorização. Admin,
login, REST, busca, preview, feeds, embeds, arquivos de data, erros, posts não públicos, carrinho, checkout, conta,
posts protegidos e paginação acima de 5 ficam fora. O plugin também exclui sessão, Set-Cookie, DONOTCACHEPAGE,
controle de cache restritivo, Vary personalizado e nonces detectáveis no HTML ou CSP. Para personalização anônima
da aplicação, exclua a rota na regra e devolva false em `openspeed_cf_public_html`.

Editar ou publicar invalida post, home, índice de posts, arquivos, RSS e paginação até 5. Aprovação ou remoção de
comentário invalida o post. O WP-Cron lê os JSONs do crítico e troca a geração do nginx antes da API. Idioma por
caminho é preservado, e `openspeed_refresh_urls` permite incluir endereços traduzidos. Tema, Elementor, opções, menu
e widget pedem purge da zona inteira. O botão também limpa os estáticos e outros hosts da zona.

Compare medianas de TTFB com GET sem cookie nem query. Depois do `MISS`, confirme `cf-cache-status: HIT`. Teste a
sessão logada e a versão atualizada depois de editar. O painel mostra o resultado e o horário do purge. Em falha
prolongada, a borda pode reter HTML até o TTL. Em retirada urgente, aplique bypass e purge pelo painel da Cloudflare.

## Desinstalação

1. Se o cache de HTML na Cloudflare estiver ligado, desligue-o, aguarde a confirmação do purge e remova a regra de cache.
2. Aguarde a conclusão dos pedidos de pré-carga. Desligue os timers com
   `sudo systemctl disable --now wp-openspeed-preload.timer wp-openspeed-queue.timer`.
   Confira se os dois serviços `.service` correspondentes pararam e pause agendadores personalizados.
3. Desative o plugin e exclua-o no WordPress. A exclusão para se houver uma trava ativa na fila ou o marcador
   `in-progress` da pré-carga. Confira os logs do serviço, conclua a tarefa interrompida e tente de novo.
4. O WordPress remove opções, travas e arquivos de pedidos. Uma nova geração desligada em `edge-epoch` impede
   que o nginx volte a servir páginas antigas. A configuração e o estado das tarefas ficam no servidor. Retire
   os arquivos de configuração do plugin no nginx e confirme a recarga antes de remover o marcador. Limpe o
   cache antigo de páginas antes de reutilizá-lo.

## Configuração

| Constante (`wp-config.php`) | Padrão | |
|---|---|---|
| `OPENSPEED_REFRESH_SECRET` | nenhum | Segredo de 32 ou mais caracteres para aquecer URLs individuais. A troca da geração do cache do nginx independe dele. |
| `OPENSPEED_REFRESH_BASE` | `http://127.0.0.1` | Por onde o PHP chega ao nginx dentro do servidor. |
| `OPENSPEED_CACHE_HEADER` | `X-OpenSpeed-Cache` | Cabeçalho da resposta com o estado do cache (`HIT`, `MISS`, `BYPASS`...). |
| `OPENSPEED_DATA_DIR` | `/var/lib/wp-openspeed` | Onde o WordPress lê o estado da tarefa de pré-carga e as cópias minificadas (só leitura). |
| `OPENSPEED_DISABLE` | `false` | Interruptor de emergência: nenhuma otimização de HTML (o painel continua funcionando). |

| Filtro / atributo | |
|---|---|
| `openspeed_optimize_request` | Devolva `false` para não otimizar a requisição atual. |
| `openspeed_refresh_urls` | Altera a lista de URLs renovadas quando um post é salvo. |
| `data-openspeed-nodelay` | Num `<script>`, deixa-o fora do adiamento. |
| `data-openspeed-nominify` | Num `<link>` ou `<script>`, mantém o arquivo original (sem cópia minificada). |
| `data-openspeed-nocritical` | Num `<link>` de folha de estilo, mantém ela bloqueando (sem CSS crítico para ela). |
| `?openspeed-nocritical=1` | Mostra a página sem CSS crítico, com o marcador que o gerador lê (estado, assinatura, folhas). |

As exclusões são editadas no painel: uma por linha, um trecho do endereço, do código ou da tag, ou uma expressão
regular entre delimitadores `#`.

## Testes

A pasta `tests/` tem um laboratório Docker que roda a configuração real do nginx:

- WordPress com PHP-FPM atrás do nginx, usando os arquivos de `server/nginx`;
- um container de ferramentas que faz o papel do servidor e roda `server/bin` como root (o gerador de segredo, a tarefa
  de pré-carga e o minificador, no modo servidor e no modo Docker, e o gerador de CSS crítico);
- testes ponta a ponta: otimizações, regras do cache, renovação com o segredo certo e errado, o cabeçalho nunca
  chegando ao PHP, renovação ao salvar, painel em inglês e português, tarefa de pré-carga e as permissões do estado
  dela, falhas mostradas e repetidas, cópias minificadas (a mesma página em cache passando à cópia nova, minificador
  quebrado, os dois modos), CSS crítico (primeira tela só com o CSS crítico idêntica pixel a pixel à página completa,
  no celular e no computador, folha alterada nunca servida velha, pedidos limitados no tempo, exclusões, páginas que
  não dá para conferir, gerador quebrado e a recuperação, donos dos arquivos), opções, permissões e nonces;
- `tests/preload-retries.sh`: a tarefa de pré-carga real com relógio e transporte simulados (esperas, limites, pedidos
  novos, rodadas interrompidas, segredo errado, respostas que não são HTML).

```sh
tests/up.sh            # precisa de Docker; http://localhost:8090
python3 tests/e2e.py
python3 tests/cloudflare.py
docker compose -f tests/docker-compose.yml exec -T tools bash /opt/repo/tests/preload-retries.sh
docker compose -f tests/docker-compose.yml exec -T tools bash /opt/repo/tests/critical-ready.sh

# Testa o menu gerado pelo PHP no Chromium, inclusive em toques que não emitem click.
gerador=$(docker compose -f tests/docker-compose.yml exec -T tools cat /usr/local/lib/wp-openspeed/critical-image)
php tests/html-reader.php --menu-fixture | docker run --rm -i --network none --pull never \
  -v "$PWD/tests/menu-touch.mjs:/opt/wp-openspeed-critical/menu-touch.mjs:ro" --entrypoint node "$gerador" menu-touch.mjs
docker compose -f tests/docker-compose.yml down -v
```

## Traduções

Os textos de origem estão em inglês. O `python3 tools/i18n.py` extrai os textos para `languages/wp-openspeed.pot`,
atualiza cada `.po` e compila o `.mo` e o `.l10n.php` (o formato rápido do WordPress 6.5+). Para outro idioma, copie
o `.pot` para `wp-openspeed-<locale>.po`, traduza e rode a ferramenta.

## Nome

O "Open" vem na frente, na tradição do OpenSSH e do OpenBSD: quer dizer código aberto, nunca porta aberta. "WP" faz parte
do nome do projeto no GitHub; o diretório do WordPress.org não aceita "WP" em nome de plugin, então uma publicação lá
teria outro nome de exibição.

## Licença

GPL-2.0-or-later. Veja [LICENSE](LICENSE).
