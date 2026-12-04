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
| **Adiar o JavaScript** | Todo script espera o primeiro evento de teclado, mouse, toque ou rolagem. A ordem é mantida e cada script roda uma vez. Código que espera `DOMContentLoaded`, `load` ou o `ready` do jQuery continua rodando. Gerenciadores de tags (GTM, gtag) rodam por último. O padrão mantém o jQuery e os scripts de início do Elementor sem atraso. |
| **Carregamento tardio** | `loading="lazy"` nativo para imagens e iframes, e IntersectionObserver para `background-image` inline. As duas primeiras imagens, iframes ocultos (como o `<noscript>` do GTM), `skip-lazy`/`no-lazy` e as suas exclusões carregam normalmente. |
| **Prioridade do LCP** | A primeira imagem recebe `fetchpriority="high"`. Um banner em `<picture>` recebe um `<link rel="preload">` por `media` de cada `<source>`, e o celular baixa só a imagem dele. |
| **Limpeza** | Tira o script de emoji e a dica de DNS dele. O Heartbeat fica desligado para visitantes e a cada 60 s no painel. |
| **Cache de página no nginx** | 10 h para páginas (10 min para 404/410). Nunca entra no cache: usuário logado, envio de formulário, URL com `?`, `/wp-admin`, login, API REST, XML-RPC, cron, feeds e carrinho, checkout e conta do WooCommerce. |
| **Renovação ao salvar** | Salvar um post renova na hora a página dele, a inicial, a do blog, as categorias e tags e os sitemaps. Mudanças em menus, templates do Elementor, tema e Personalizar pedem uma renovação geral. |
| **Painel** | Estado do cache, última renovação geral, lista de conferência da configuração do servidor, limpar e pré-carregar, renovar uma URL, regenerar o CSS do Elementor sem apagar arquivos, limpar o cache de objetos, prévia otimizada, opções e exclusões. Menu **Cache** na barra de administração e link **Renovar cache** na lista de posts. |
| **Redes de segurança** | Se uma otimização falhar (limite do PCRE, exceção), sai o HTML original. `OPENSPEED_DISABLE` desliga todas as otimizações. `?openspeed-off=1` mostra uma página sem otimização. |

## Instalação

### 1. O plugin (qualquer servidor)

Copie `plugin/wp-openspeed` para `wp-content/plugins/` e ative. As otimizações de HTML começam na hora. O menu **WP
OpenSpeed** tem o cartão **Configuração do servidor**, que mostra o que está funcionando.

### 2. O cache de página (nginx)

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
  templates).
- A tarefa lê o `sitemap_index.xml` (Yoast SEO, Rank Math) ou o `wp-sitemap.xml` (núcleo).
- Precisa de `bash`, `curl` e `flock`.

**Docker:** quando o nginx só é alcançável pela rede do Docker, defina `DOCKER_CONTAINER` com o container do nginx.
Os pedidos passam a rodar dentro dele, que precisa ter `curl`. Use em `QUEUE_DIR` o caminho no host do volume de
uploads.

O segredo nunca vai para a linha de comando: a tarefa o passa pela entrada padrão e o curl lê o cabeçalho de um
arquivo temporário privado.

## Configuração

| Constante (`wp-config.php`) | Padrão | |
|---|---|---|
| `OPENSPEED_REFRESH_SECRET` | nenhum | Segredo de renovação, 32+ caracteres. Sem ele, nada é renovado ao salvar. |
| `OPENSPEED_REFRESH_BASE` | `http://127.0.0.1` | Por onde o PHP chega ao nginx dentro do servidor. |
| `OPENSPEED_CACHE_HEADER` | `X-OpenSpeed-Cache` | Cabeçalho da resposta com o estado do cache (`HIT`, `MISS`, `BYPASS`...). |
| `OPENSPEED_DISABLE` | `false` | Interruptor de emergência: nenhuma otimização de HTML (o painel continua funcionando). |

| Filtro / atributo | |
|---|---|
| `openspeed_optimize_request` | Devolva `false` para não otimizar a requisição atual. |
| `openspeed_refresh_urls` | Altera a lista de URLs renovadas quando um post é salvo. |
| `data-openspeed-nodelay` | Num `<script>`, deixa-o fora do adiamento. |

As exclusões são editadas no painel: uma por linha, um trecho do endereço, do código ou da tag, ou uma expressão
regular entre delimitadores `#`.

## Testes

A pasta `tests/` tem um laboratório Docker que roda a configuração real do nginx:

- WordPress com PHP-FPM atrás do nginx, usando os arquivos de `server/nginx`;
- um container de ferramentas que roda `server/bin` (o gerador de segredo e a tarefa de pré-carga);
- testes ponta a ponta: otimizações, regras do cache, renovação com o segredo certo e errado, o cabeçalho nunca
  chegando ao PHP, renovação ao salvar, painel em inglês e português, tarefa de pré-carga, opções, permissões e
  nonces.

```sh
tests/up.sh            # precisa de Docker; http://localhost:8090
python3 tests/e2e.py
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
