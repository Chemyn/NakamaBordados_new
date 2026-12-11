import type { Product } from '@/types/product';
import { animeForProduct, garmentsForProduct, priceRange } from '@/lib/product-seo';

/**
 * Páginas de colección generadas en el build (/ropa-anime/<slug>/).
 *
 * Cada página reúne los productos que coinciden en el catálogo y se apoya en
 * datos propios (personajes, prendas, precios, número de diseños) para no ser
 * una página delgada. Solo se publican series con suficientes diseños.
 */
export interface CatalogCollection {
  slug: string;
  /** Enlace a la tienda filtrada con todos los diseños. */
  storeHref: string;
  /** Nombre corto para enlaces ("One Piece", "Gorras"). */
  name: string;
  /** Encabezado principal de la página. */
  title: string;
  /** Primer párrafo, escrito a mano para cada colección. */
  intro: string;
  kind: 'anime' | 'category';
  matches: (product: Product) => boolean;
}

const anime = (slug: string, name: string, intro: string, displayName = name): CatalogCollection => ({
  slug,
  storeHref: `/store/?search=${encodeURIComponent(name)}`,
  name: displayName,
  title: `Ropa de ${displayName}`,
  intro,
  kind: 'anime',
  matches: product => animeForProduct(product) === name,
});

const hasCategory = (product: Product, test: (category: string) => boolean) => (product.categories || []).some(test);

export const catalogCollections: CatalogCollection[] = [
  anime('jujutsu-kaisen', 'Jujutsu Kaisen', 'Diseños inspirados en Jujutsu Kaisen: Gojo, Sukuna, Itadori, Megumi y los demás hechiceros de la escuela de Tokio.'),
  anime('one-piece', 'One Piece', 'Diseños inspirados en One Piece, de Luffy y los Sombrero de Paja a los aliados y villanos del Grand Line.'),
  anime('demon-slayer', 'Demon Slayer', 'Diseños inspirados en Demon Slayer (Kimetsu no Yaiba): Tanjiro, Nezuko, Zenitsu, Inosuke y los Pilares del Cuerpo de Cazadores.'),
  anime('dragon-ball', 'Dragon Ball', 'Diseños inspirados en Dragon Ball: Goku, Vegeta y los guerreros Z, desde la saga clásica hasta Super.'),
  anime('naruto', 'Naruto', 'Diseños inspirados en Naruto y Naruto Shippuden: el Equipo 7, Akatsuki y los ninjas de la Aldea de la Hoja.'),
  anime('berserk', 'Berserk', 'Diseños inspirados en Berserk, el manga de Kentaro Miura: Guts, Griffith y la Banda del Halcón.'),
  anime('hunter-x-hunter', 'Hunter x Hunter', 'Diseños inspirados en Hunter x Hunter: Gon, Killua, Hisoka y la Brigada Fantasma.'),
  anime('attack-on-titan', 'Attack on Titan', 'Diseños inspirados en Attack on Titan (Shingeki no Kyojin): Levi, Eren, Mikasa y la Legión de Reconocimiento.'),
  anime('evangelion', 'Evangelion', 'Diseños inspirados en Neon Genesis Evangelion: la Unidad 01, Rei, Asuka y Shinji.'),
  anime('chainsaw-man', 'Chainsaw Man', 'Diseños inspirados en Chainsaw Man: Denji, Pochita, Power, Makima y los cazadores de demonios.'),
  anime('bleach', 'Bleach', 'Diseños inspirados en Bleach: Ichigo, los Shinigami del Gotei 13 y los Arrancar.'),
  {
    slug: 'ropa-bordada',
    storeHref: '/store/?category=bordados',
    name: 'Ropa bordada',
    title: 'Ropa de anime bordada',
    intro: 'Playeras, sudaderas y hoodies con diseños de anime bordados con hilo, que dan relieve y textura a cada personaje.',
    kind: 'category',
    matches: product => hasCategory(product, category => category === 'bordados' || category.endsWith('-bordados') || category.endsWith('-bordado')),
  },
  {
    slug: 'ropa-estampada',
    storeHref: '/store/?search=estampado',
    name: 'Ropa estampada',
    title: 'Ropa de anime estampada',
    intro: 'Ilustraciones de anime estampadas a todo color en playeras, sudaderas y hoodies, además de diseños que combinan bordado y estampado.',
    kind: 'category',
    matches: product => hasCategory(product, category => category.includes('estampad')),
  },
  {
    slug: 'gorras',
    storeHref: '/store/?search=gorra',
    name: 'Gorras',
    title: 'Gorras de anime',
    intro: 'Gorras con diseños de anime del catálogo de Nakama Bordados. Abre cada ficha para ver los modelos y colores disponibles.',
    kind: 'category',
    matches: product => hasCategory(product, category => category.startsWith('gorra')),
  },
];

/** Etiquetas de WooCommerce que no son personajes (técnica, códigos de unidad). */
const NON_CHARACTER_TAG = /^(bordado|bordados|estampado|estampados|eva-\d+)$/i;

/** Máximo de tarjetas por página; el resto queda a un clic en la tienda. */
export const MAX_COLLECTION_CARDS = 60;

/** Mínimo de diseños para publicar una colección (evita páginas delgadas). */
export const MIN_COLLECTION_PRODUCTS = 6;

export function findCollection(slug: string): CatalogCollection | undefined {
  return catalogCollections.find(collection => collection.slug === slug);
}

export interface CollectionSummary {
  products: Product[];
  characters: string[];
  garments: string[];
  lowPrice: number;
}

/** Productos de la colección (más vendidos primero) y datos para el texto de la página. */
export function summarizeCollection(collection: CatalogCollection, catalog: Product[]): CollectionSummary {
  const products = catalog
    .filter(collection.matches)
    .sort((a, b) => (b.salesCount || 0) - (a.salesCount || 0));

  const characterCounts = new Map<string, number>();
  for (const product of products) {
    for (const tag of product.tags || []) if (!NON_CHARACTER_TAG.test(tag.trim())) characterCounts.set(tag, (characterCounts.get(tag) || 0) + 1);
  }
  const characters = [...characterCounts.entries()]
    .sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0], 'es'))
    .map(([name]) => name);

  const garmentOrder = ['playera', 'sudadera', 'hoodie', 'tank top', 'gorra'];
  const rank = (garment: string) => (garmentOrder.includes(garment) ? garmentOrder.indexOf(garment) : garmentOrder.length);
  const garments: string[] = [];
  for (const product of products) {
    for (const garment of garmentsForProduct(product)) if (!garments.includes(garment)) garments.push(garment);
  }
  garments.sort((a, b) => rank(a) - rank(b));

  const prices = products.map(product => priceRange(product).low).filter(price => price > 0);
  return { products, characters, garments, lowPrice: prices.length ? Math.min(...prices) : 0 };
}
