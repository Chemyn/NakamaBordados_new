import type { Product } from '@/types/product';
import { SITE_NAME, SITE_URL } from './seo';

/**
 * SEO de las fichas de producto: títulos, descripciones y datos estructurados
 * a partir de lo que ya existe en WooCommerce (categorías = anime, etiquetas =
 * personaje, atributo Estilo = prenda). No requiere capturar datos nuevos.
 */

/** Ruta canónica de una ficha estática. */
export function productPath(slug: string): string {
  return `/producto/${encodeURIComponent(slug)}/`;
}

/** Solo los slugs simples se generan como página estática (los demás usan /product/?id=). */
export function isStaticProductSlug(slug: string): boolean {
  return /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug);
}

/** Enlace interno a una ficha: la página estática si existe, si no la ruta de respaldo. */
export function productHref(slug: string): string {
  if (isStaticProductSlug(slug)) return productPath(slug);
  // WooCommerce puede entregar slugs ya codificados (p. ej. "m%c2%b2"): no recodificar.
  let decoded = slug;
  try {
    decoded = decodeURIComponent(slug);
  } catch {
    // Slug con % sueltos: se codifica tal cual.
  }
  return `/product/?id=${encodeURIComponent(decoded)}`;
}

/**
 * Anime por prefijo de categoría (las categorías de WooCommerce se llaman
 * "<anime>-bordados", "<anime>-estampado", etc.). El orden importa: los
 * prefijos más específicos van primero.
 */
export const ANIME_BY_CATEGORY_PREFIX: ReadonlyArray<readonly [string, string]> = [
  ['jujutsu-kaisen', 'Jujutsu Kaisen'],
  ['naruto', 'Naruto'],
  ['dragon-ball', 'Dragon Ball'],
  ['one-piece', 'One Piece'],
  ['attack-on-titans', 'Attack on Titan'],
  ['attack-on-titan', 'Attack on Titan'],
  ['shingeki', 'Attack on Titan'],
  ['junji-ito', 'Junji Ito'],
  ['my-hero-academia', 'My Hero Academia'],
  ['jojos', "JoJo's Bizarre Adventure"],
  ['hunter-x-hunter', 'Hunter x Hunter'],
  ['evangelion', 'Evangelion'],
  ['chainsaw-man', 'Chainsaw Man'],
  ['demon-slayer', 'Demon Slayer'],
  ['kimetsu', 'Demon Slayer'],
  ['berserk', 'Berserk'],
  ['bleach', 'Bleach'],
  ['pokemon', 'Pokémon'],
  ['akira', 'Akira'],
  ['vinland-saga', 'Vinland Saga'],
  ['vagabond', 'Vagabond'],
  ['tokyo-ghoul', 'Tokyo Ghoul'],
  ['frieren', 'Frieren'],
  ['7-pecados-capitales', 'Los 7 pecados capitales'],
  ['soul-eater', 'Soul Eater'],
  ['solo-leveling', 'Solo Leveling'],
  ['one-punch-man', 'One Punch Man'],
  ['kagurabachi', 'Kagurabachi'],
  ['kaiju-no-8', 'Kaiju No. 8'],
  ['haikyu', 'Haikyu!!'],
  ['hajime-no-ippo', 'Hajime no Ippo'],
  ['gachiakuta', 'Gachiakuta'],
  ['fullmetal-alchemist', 'Fullmetal Alchemist'],
  ['boku-no-hero', 'My Hero Academia'],
  ['dan-da-dan', 'Dandadan'],
  ['dandadan', 'Dandadan'],
  ['baki', 'Baki'],
  ['studio-ghibli', 'Studio Ghibli'],
  ['howls-moving-castle', 'Studio Ghibli'],
  ['black-clover', 'Black Clover'],
  ['death-note', 'Death Note'],
  ['fire-force', 'Fire Force'],
  ['blue-lock', 'Blue Lock'],
  ['slam-dunk', 'Slam Dunk'],
  ['inuyasha', 'Inuyasha'],
  ['los-caballeros-del-zodiaco', 'Los Caballeros del Zodiaco'],
  ['record-of-ragnarok', 'Record of Ragnarok'],
  ['nana', 'Nana'],
  ['darling-in-the-franxx', 'Darling in the Franxx'],
  ['los-diarios-de-la-boticaria', 'Los diarios de la boticaria'],
  ['apothecary', 'Los diarios de la boticaria'],
];

export function animeForProduct(product: Pick<Product, 'categories'>): string | null {
  for (const category of product.categories || []) {
    const match = ANIME_BY_CATEGORY_PREFIX.find(([prefix]) => category === prefix || category.startsWith(`${prefix}-`));
    if (match) return match[1];
  }
  return null;
}

/** Nombre comercial en español de cada valor del atributo Estilo. */
const GARMENT_BY_STYLE: Record<string, string> = {
  't-shirt': 'playera',
  oversize: 'playera oversize',
  'acid wash': 'playera acid wash',
  'tank top': 'tank top',
  sudadera: 'sudadera',
  hoodie: 'hoodie',
};

/** Prendas disponibles, en orden de búsqueda (playera, sudadera, hoodie…), sin repetir. */
export function garmentsForProduct(product: Pick<Product, 'variations' | 'categories' | 'name'>): string[] {
  const styles = new Set<string>();
  for (const variation of product.variations || []) {
    const style = (variation.attributes?.Estilo || variation.attributes?.Style || '').trim().toLowerCase();
    if (style) styles.add(style);
  }
  const garments: string[] = [];
  const push = (garment: string) => {
    if (!garments.includes(garment)) garments.push(garment);
  };
  if (styles.has('t-shirt') || styles.has('oversize') || styles.has('acid wash')) push('playera');
  if (styles.has('sudadera')) push('sudadera');
  if (styles.has('hoodie')) push('hoodie');
  if (styles.has('tank top')) push('tank top');
  for (const style of styles) {
    const known = GARMENT_BY_STYLE[style];
    if (!known) push(style);
  }
  if (garments.length === 0 && (product.categories || []).some(category => category.includes('gorra'))) push('gorra');
  return garments;
}

/** "bordado", "estampado" o "bordado y estampado", según la categoría. */
export function techniqueForProduct(product: Pick<Product, 'categories'>): string | null {
  const categories = product.categories || [];
  if (categories.some(category => category.startsWith('bordado-con-estampado'))) return 'bordado y estampado';
  if (categories.some(category => category.includes('bordad'))) return 'bordado';
  if (categories.some(category => category.includes('estampad'))) return 'estampado';
  return null;
}

function joinSpanish(items: string[]): string {
  if (items.length <= 1) return items.join('');
  return `${items.slice(0, -1).join(', ')} y ${items[items.length - 1]}`;
}

function capitalize(text: string): string {
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : text;
}

/** Concordancia de la técnica con las prendas ("playera bordada", "playera y sudadera bordadas", "playera y hoodie bordados"). */
function techniqueAdjective(technique: string, garments: string[]): string {
  const feminine = garments.every(garment => ['playera', 'sudadera', 'gorra'].includes(garment));
  const plural = garments.length > 1;
  const inflect = (stem: string) => `${stem}${feminine ? 'a' : 'o'}${plural ? 's' : ''}`;
  if (technique === 'bordado y estampado') return `${inflect('bordad')} y ${inflect('estampad')}`;
  return inflect(technique === 'bordado' ? 'bordad' : 'estampad');
}

const TITLE_LIMIT = 65;

/** Ficha del producto que crea el plugin Nakama Gift Cards. */
export const GIFT_CARD_PATH = '/producto/tarjeta-de-regalo-nakama/';

/** "$300 a $2,000 MXN" (o un solo monto). */
function giftCardAmounts(product: Product): string {
  const { low, high } = priceRange(product);
  if (low <= 0) return '';
  return high > low ? `${formatMXN(low)} a ${formatMXN(high)} MXN` : `${formatMXN(low)} MXN`;
}

/**
 * Patrón: "{Nombre} de {Anime}: {prendas} {técnica} | Nakama Bordados".
 * Se recorta por partes (sufijo de marca, luego prendas) para no exceder ~65 caracteres.
 */
export function buildProductTitle(product: Product): string {
  if (product.isGiftCard) {
    const amounts = giftCardAmounts(product);
    const base = `Tarjeta de regalo de ropa de anime${amounts ? `: ${amounts}` : ''}`;
    const branded = `${base} | ${SITE_NAME}`;
    return branded.length <= TITLE_LIMIT ? branded : base;
  }
  const anime = animeForProduct(product);
  const nameLower = product.name.toLowerCase();
  const subject = anime && !nameLower.includes(anime.toLowerCase()) ? `${product.name} de ${anime}` : product.name;
  const garments = garmentsForProduct(product);
  const technique = techniqueForProduct(product);
  const brand = ` | ${SITE_NAME}`;

  const garmentPhrase = (list: string[]) => {
    if (list.length === 0) return '';
    const base = joinSpanish(list);
    return technique ? `: ${base} ${techniqueAdjective(technique, list)}` : `: ${base}`;
  };

  const candidates = [
    `${subject}${garmentPhrase(garments.slice(0, 3))}${brand}`,
    `${subject}${garmentPhrase(garments.slice(0, 3))}`,
    `${subject}${garmentPhrase(garments.slice(0, 2))}`,
    `${subject}${garmentPhrase(garments.slice(0, 1))}`,
    `${subject}${brand}`,
  ];
  return candidates.find(candidate => candidate.length <= TITLE_LIMIT) ?? subject;
}

/** Precio mínimo y máximo entre las variaciones (o el precio simple). */
export function priceRange(product: Product): { low: number; high: number } {
  const prices = (product.variations || []).map(variation => variation.price).filter(price => price > 0);
  if (prices.length === 0) return { low: product.price, high: product.price };
  return { low: Math.min(...prices), high: Math.max(...prices) };
}

const formatMXN = (value: number) => `$${Math.round(value).toLocaleString('es-MX')}`;

/**
 * Descripción única por producto. La descripción de WooCommerce suele ser un
 * texto genérico repetido, así que se arma con nombre, anime, personaje,
 * prendas y precio.
 */
export function buildProductDescription(product: Product): string {
  if (product.isGiftCard) {
    const amounts = giftCardAmounts(product);
    return `Regala ropa de anime bordada sin adivinar la talla: tarjeta de regalo Nakama${amounts ? ` de ${amounts}` : ''}. Llega por correo, se canjea en la página de pago y el saldo no vence.`;
  }
  const anime = animeForProduct(product);
  const character = (product.tags || [])[0];
  const garments = garmentsForProduct(product);
  const technique = techniqueForProduct(product);
  const { low } = priceRange(product);

  const who = [anime, character && !product.name.toLowerCase().includes(character.toLowerCase()) ? character : null]
    .filter(Boolean)
    .join(', ');
  const subject = who ? `${product.name} (${who})` : product.name;
  const what = garments.length
    ? `${capitalize(joinSpanish(garments))}${technique ? ` con diseño ${technique}` : ''}`
    : `Diseño ${technique ?? 'exclusivo'}`;
  const price = low > 0 ? ` desde ${formatMXN(low)} MXN` : '';

  return `${subject}: ${what}${price}. Hecho en México por Nakama Bordados, con envíos a todo el país. Elige estilo, color y talla.`;
}

type JsonLd = Record<string, unknown>;

function availability(product: Product): string {
  if (product.drop?.status === 'presale') return 'https://schema.org/PreOrder';
  const variations = product.variations || [];
  const allOut = variations.length > 0 && variations.every(variation => typeof variation.stock === 'number' && variation.stock <= 0);
  return allOut ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock';
}

/** JSON-LD Product + BreadcrumbList de la ficha. */
export function buildProductJsonLd(product: Product, collection?: { name: string; path: string }): JsonLd {
  const url = `${SITE_URL}${productPath(product.id)}`;
  const { low, high } = priceRange(product);
  const offerCount = Math.max(1, (product.variations || []).length);
  const reviews = product.reviews || [];
  const anime = animeForProduct(product);

  const productNode: JsonLd = {
    '@type': 'Product',
    '@id': `${url}#product`,
    name: product.name,
    url,
    image: product.images.slice(0, 6),
    description: buildProductDescription(product),
    sku: product.sku || undefined,
    brand: { '@type': 'Brand', name: SITE_NAME },
    category: anime ? `Ropa de anime > ${anime}` : 'Ropa de anime',
    offers: {
      '@type': 'AggregateOffer',
      priceCurrency: 'MXN',
      lowPrice: low.toFixed(2),
      highPrice: high.toFixed(2),
      offerCount,
      availability: availability(product),
      url,
      seller: { '@id': `${SITE_URL}/#store` },
    },
  };

  if (reviews.length > 0) {
    const average = reviews.reduce((sum, review) => sum + review.rating, 0) / reviews.length;
    productNode.aggregateRating = {
      '@type': 'AggregateRating',
      ratingValue: average.toFixed(1),
      reviewCount: reviews.length,
      bestRating: 5,
      worstRating: 1,
    };
  }

  const breadcrumbs = [
    { name: 'Inicio', item: `${SITE_URL}/` },
    { name: 'Ropa de anime', item: `${SITE_URL}/ropa-anime/` },
    ...(collection ? [{ name: collection.name, item: `${SITE_URL}${collection.path}` }] : []),
    { name: product.name, item: url },
  ];

  return {
    '@context': 'https://schema.org',
    '@graph': [
      productNode,
      {
        '@type': 'BreadcrumbList',
        itemListElement: breadcrumbs.map((crumb, index) => ({ '@type': 'ListItem', position: index + 1, ...crumb })),
      },
    ],
  };
}

/** Serializa JSON-LD de forma segura para un <script> (sin cierre de etiqueta). */
export function jsonLdScript(data: unknown): string {
  return JSON.stringify(data).replace(/</g, '\\u003c');
}
