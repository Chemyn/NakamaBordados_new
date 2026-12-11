# Auditoría de marketing y SEO: Nakama Bordados

Fecha: 11 de diciembre de 2026
Metodología: skills `seo-audit`, `cro`, `schema`, `ai-seo` y `competitors` (carpeta `marketingskills-b985a4d`), revisión del código, del sitio en producción y de cinco tiendas de la competencia.
Límites: no tuve acceso a Search Console ni a GA4, y la cuota diaria de PageSpeed Insights estaba agotada. Las métricas de velocidad son mediciones propias en el navegador de escritorio, no datos de campo.

---

## Resumen ejecutivo

El sitio tiene buena base (precios competitivos, "227 vendidos" como prueba social, cotizador, drops, afiliados, Meta CAPI), pero **Google y los buscadores de IA casi no pueden ver el catálogo**:

1. **Las 559 fichas de producto comparten el mismo título y descripción** ("Nakama Bordados - Streetwear Anime Premium"). Son un solo HTML vacío (`/product/?id=…`) que se rellena con JavaScript, sin datos estructurados de producto.
2. **Las páginas de categoría no se pueden indexar**: todas las variantes `/store/?category=…` declaran como canónica `/store/`. Tampoco existen páginas por anime (One Piece, Jujutsu Kaisen…), que es como busca la gente y como organiza su tienda la competencia.
3. **El cotizador, las FAQ, la guía de tallas y las promociones no tienen título propio** y no están en el sitemap.
4. **La home pesa unos 9 MB**, y 7.2 MB son el video del hero.
5. **Navidad**: hoy es 11 de diciembre. Makomo ya muestra "Pide antes del 12 de diciembre y te llega para Navidad" y Nakama no muestra ninguna fecha límite.

Arreglar los puntos 1 a 3 es lo que más vistas orgánicas puede traer. El punto 5 es la victoria más rápida de esta semana.

---

## 1. SEO técnico (crawl e indexación)

| # | Problema | Impacto | Evidencia | Solución |
|---|---|---|---|---|
| 1.1 | Fichas de producto sin título, descripción ni schema propios | **Alto** | `curl` de `/product/?id=levi-ackerman-look` devuelve el título genérico y 0 `<h1>`. Ya renderizada, sigue con título genérico y 0 bloques JSON-LD. [page.tsx](../src/app/product/page.tsx) es `'use client'` y lee `?id=`. | Generar una página estática por producto: `/producto/[slug]/` con `generateStaticParams` + `generateMetadata` + JSON-LD `Product` (nombre, imágenes, marca, `AggregateOffer` con precio mínimo y máximo en MXN, disponibilidad y `aggregateRating` cuando haya reseñas). El precio y el stock pueden seguir refrescándose en el cliente. Requiere reconstruir el sitio al publicar productos nuevos (build nocturno o disparado desde WordPress). |
| 1.2 | Los crawlers de IA no ven ningún producto | **Alto** | GPTBot, ClaudeBot y PerplexityBot no ejecutan JS; el HTML de la ficha solo trae el esqueleto. | Se resuelve con el punto 1.1. |
| 1.3 | Dos variantes de URL por producto | Medio | `/producto/x/` hace 301 a `/product/?slug=x`, pero el sitemap y la canónica usan `?id=x`. | Con 1.1, unificar todo en `/producto/slug/` y redirigir con 301 `?id=` y `?slug=` mediante `RewriteCond %{QUERY_STRING}` en [.htaccess](../.htaccess). |
| 1.4 | Categorías no indexables | **Alto** | [store/layout.tsx](../src/app/store/layout.tsx) fija `canonical: '/store/'` para todos los `?category=`. | Crear páginas estáticas de colección con texto propio (como ya existen [ropa-anime/playeras](../src/app/ropa-anime/playeras/page.tsx) y sudaderas): `/ropa-anime/gorras/`, `/bordados/`, `/estampados/` y **una por anime** (ver 2.3). |
| 1.5 | Páginas sin título ni canónica propios | Medio-alto | `/cotizador/`, `/faq/`, `/guia-de-tallas/`, `/promociones/` muestran el título por defecto y 0 `<h1>` en HTML. `/drops/` tampoco tiene canónica. | Partir cada una en un `page.tsx` de servidor con `metadata` y un componente cliente. El cotizador es la página de mayor intención comercial: "bordado personalizado", "parches bordados personalizados", "gorras bordadas personalizadas". |
| 1.6 | El sitemap omite páginas clave | Medio | [sitemap.ts](../src/app/sitemap.ts) solo incluye home, store, ropa-anime, drops y colecciones. | Añadir cotizador, FAQ, guía de tallas, promociones y las nuevas colecciones. |
| 1.7 | HTTP no redirige a HTTPS | Medio | `http://nakamabordados.com/` responde 200 (contenido duplicado). | Regla 301 a `https://` al inicio del `.htaccess`, junto a la de `www`. |
| 1.8 | Dos `<h1>` en home y en ficha | Bajo | Home: "Domina el Grand Line" + "Ropa de anime y bordados personalizados". Ficha: título móvil + escritorio. | Dejar un solo `<h1>` (el descriptivo) y pasar el otro a `<p>`/`<h2>` o renderizar uno solo según el breakpoint. |
| 1.9 | Sin verificación de cobertura | — | Sin acceso. | Revisar en Search Console las páginas indexadas, el informe "Duplicada, Google eligió otra canónica" y dar de alta Bing Webmaster Tools (alimenta a ChatGPT y Copilot). |

## 2. SEO on-page y contenido

**2.1 Nombres de producto sin palabras clave.** Nakama: "Levi Ackerman Look". ICY Streetwear: "GOJO - JUJUTSU KAISEN - SUDADERA BORDADA". Makomo: "JOSUKE | JOJOS | PLAYERA NEGRA". La gente busca por personaje + anime + prenda.
Plantilla de título para la ficha (punto 1.1):
`{Personaje / diseño} de {Anime}: sudadera, playera y hoodie bordado | Nakama Bordados`
Hace falta un campo "anime/serie" por producto en WooCommerce (etiqueta o atributo).

**2.2 Copy de la ficha poco concreto.** "COLECCIÓN OFICIAL NAKAMA / CALIDAD PREMIUM GRAND LINE" no responde lo que busca el comprador. Sustituir por datos verificables: tipo de bordado, gramaje (ya se usa "Oversize premium 240 g/m²" en la home), hecho en México y fecha estimada de entrega.

**2.3 Páginas por anime (mayor oportunidad de contenido).** Por el vocabulario de los slugs, el catálogo se concentra en One Piece (Luffy, Zoro, Chopper), Jujutsu Kaisen (Gojo, Sukuna, Geto, Toji), Dragon Ball (Goku, Vegeta), Berserk (Guts), Attack on Titan (Levi, Eren), Demon Slayer (Tanjiro, Zenitsu), Naruto (Obito), Hunter x Hunter (Killua), Evangelion y Hajime no Ippo.
Crear `/ropa-anime/one-piece/`, `/ropa-anime/jujutsu-kaisen/` y demás, cada una con una introducción propia, la cuadrícula de productos, preguntas frecuentes y enlaces cruzados. Es lo que hace Makomo con su menú "SERIES".

**2.4 Contenido de apoyo (pocas páginas, bien hechas):**
- Bordado vs. estampado DTF: diferencias, durabilidad y precio.
- Cómo lavar y cuidar una prenda bordada (enlazado desde la pestaña "Cuidado" de cada ficha).
- Guía de tallas oversize vs. clásica (ya existe la página; falta título y texto indexable).
- Regalos de anime para Navidad, Día del Niño o San Valentín (páginas de temporada que se reutilizan cada año).

## 3. Velocidad

| Página | Peso transferido | LCP (escritorio, fibra) | Problema principal |
|---|---|---|---|
| Home | ~9 MB | 1.0 s | `onepiece-1.webm` pesa **7.2 MB**; en 4G móvil es lento y caro. |
| Ficha | ~1.1 MB | 2.2 s | Correcto (imágenes AVIF), pero carga el logo de 2048 px. |

- Video del hero: dejar `poster` + `preload="none"`, cargarlo solo en escritorio o tras la primera interacción y comprimirlo a menos de 1.5 MB.
- Logo: `LOGO-NAKAMA-scaled-2048x926.png` se muestra a 88 px en el header y en el footer. Servir una versión de 176 px (2x) en WebP o AVIF.
- Cuando se restablezca la cuota, medir datos de campo en PageSpeed Insights (móvil).

## 4. Conversión (CRO)

**Victorias rápidas**
1. **Fecha límite de Navidad (hoy).** Barra superior: "Pide antes del DD de diciembre y llega para Navidad", calculada con el tiempo de elaboración + envío. Después de esa fecha: "¿Llegas tarde? Regala una tarjeta de regalo Nakama".
2. **No mostrar estrellas vacías.** La ficha muestra 5 estrellas vacías y "Sé el primero en calificar", lo que resta confianza. Ocultarlas cuando hay 0 reseñas y mostrar en su lugar "X vendidos" (dato que ya existe en la home).
3. **Fecha estimada de entrega** visible junto al botón de compra ("Llega entre el 18 y el 22 de dic."), en vez de solo los días de elaboración.

**Cambios de alto impacto**
4. **Reseñas con foto.** Makomo usa Loox. Enviar una solicitud de reseña por correo o WhatsApp 7 días después de la entrega (el plugin de seguimiento de Envía ya conoce la fecha) con un cupón a cambio de una foto. Las reseñas habilitan las estrellas en Google (`aggregateRating`).
5. **Pagos a plazos para tickets de $360 a $660.** ICY y Makomo ofrecen Addi; Makomo además Mercado Pago. Nakama solo anuncia 3 MSI desde $2,000. Evaluar Aplazo, Kueski Pay o Mercado Pago (pago en abonos sin tarjeta).
6. **Formulario "Avísame" en drops y reposiciones** (correo o WhatsApp), para construir una lista propia y no depender solo de Meta Ads.

**Ideas para A/B test**
- Hero de la home: "Domina el Grand Line" frente a una promesa concreta ("Ropa de anime bordada en México: playeras, sudaderas y gorras").
- Ficha: precio "desde $360" frente al rango "$360 - $660".

## 5. Medición

[analytics.ts](../src/lib/analytics.ts) solo envía `PageView`, `ViewContent`, `AddToCart` y `Purchase`. Faltan:

| Evento | Por qué importa |
|---|---|
| `InitiateCheckout` / `begin_checkout` | Permite ver dónde se rompe el embudo y ayuda a optimizar Meta. |
| `Lead` / `generate_lead` al enviar el cotizador | Sin él, Meta no puede optimizar campañas de prendas personalizadas. |
| `Search` | Muestra qué anime buscan los visitantes y no encuentran (ideas de diseños nuevos). |
| `view_item_list`, `select_item` | Rendimiento por colección. |

## 6. Mercado y competencia

| Tienda | Precios | Lo que les funciona |
|---|---|---|
| [ICY Streetwear](https://www.icy-streetwear.mx/collections/sudaderas-bordadas) | Sudadera bordada $650, playera bordada $350 | Nombres "PERSONAJE - ANIME - PRENDA", colecciones por prenda, página de parches personalizados, Addi, TikTok |
| [Makomo](https://makomomx.com/collections/best-seller) | Playeras $499-549 | Menú por SERIES, drops mensuales, reseñas con foto (Loox), Addi + Mercado Pago, banner de corte navideño |
| [Manada MX](https://mxmanada.com/) | Desde $290 | Bordado + DTF, catálogo de más vendidos |
| [Patch Haus](https://www.instagram.com/patch_haus/) | — | Parches y personalización (incluye mascotas), muy apoyado en Instagram |
| [Mercado Libre](https://listado.mercadolibre.com.mx/sudadera-de-anime) | $300-650 | Envío gratis + MSI, mucha demanda de One Piece, JJK, Demon Slayer y Chainsaw Man |

**Lectura:** los precios de Nakama ($360-$660) están en línea con el mercado. La diferencia no está en el precio sino en que **la competencia es encontrable** (nombres y colecciones con palabras clave), **genera confianza** (reseñas con foto) y **facilita el pago** (pagos a plazos sin tarjeta).

**Canales con tracción:**
- **TikTok Shop LIVE**: según TikTok, la categoría de streetwear creció 84 % interanual y las subastas en vivo son el 40 % de sus ventas (dato global de junio de 2026, no específico de México). Videos de la bordadora trabajando y lanzamientos en vivo encajan con el modelo de drops.
- **Mercado Libre** como canal adicional para los más vendidos (la demanda de "sudadera de anime" ya está ahí).
- **Google Merchant Center (fichas gratuitas en Shopping)**: verificar si el catálogo de WooCommerce ya está conectado; si no, es tráfico gratuito con intención de compra.
- **Programa de afiliados** (ya existe): reclutar microcreadores de anime en TikTok e Instagram con código propio.
- **Tendencias:** las colaboraciones de One Piece, JJK y Naruto siguen generando demanda; anticipar diseños según los estrenos de temporada.

## 7. Plan priorizado

**Esta semana (victorias rápidas)**
1. Barra de fecha límite de Navidad y tarjeta de regalo.
2. Ocultar las estrellas vacías y mostrar "X vendidos" en la ficha.
3. Redirección HTTP→HTTPS.
4. Metadata y `<h1>` del cotizador, FAQ, guía de tallas, promociones y drops; añadirlas al sitemap.
5. Comprimir o diferir el video del hero y reducir el logo.

**Próximas 2 a 4 semanas (alto impacto)**
6. Fichas estáticas `/producto/[slug]/` con metadata y JSON-LD `Product`, más redirecciones 301.
7. Campo "anime" en WooCommerce + plantilla de títulos con palabras clave.
8. Páginas por anime y por prenda (gorras, bordados, estampados).
9. Eventos `InitiateCheckout`, `Lead` y `Search`.
10. Flujo de solicitud de reseñas con foto.

**Largo plazo**
11. Pagos a plazos sin tarjeta.
12. TikTok Shop / LIVE de drops y presencia en Mercado Libre.
13. Contenido de apoyo (bordado vs. DTF, cuidado, regalos de temporada).
14. Google Merchant Center y Bing Webmaster Tools.

### Fuentes externas
- [TikTok Newsroom: TikTok Shop LIVE, moda y coleccionables (ago. 2026)](https://newsroom.tiktok.com/tiktokshoplivefashionandcollectables?lang=en-GB)
- [Etsy México: sudaderas anime](https://www.etsy.com/mx/market/sudaderas_anime)
- [Mercado Libre: bordados anime](https://listado.mercadolibre.com.mx/bordados-anime)
- [HOODEE](https://hoodee.mx/)
