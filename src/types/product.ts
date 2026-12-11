import type { DropCampaign } from './drop';

export interface Variation {
  id: string;
  databaseId?: number;
  sku: string;
  price: number;
  /** Precio regular (sin oferta); si > price hay descuento activo */
  regularPrice?: number;
  images?: string[];
  /** srcset de cada imagen (mismo índice que images); '' si no hay tamaños. */
  imageSrcsets?: string[];
  attributes: {
    Color?: string;
    Estilo?: string;
    Talla?: string;
    [key: string]: string | undefined;
  };
  /**
   * Stock efectivo de la prenda base compartida (plugin nakama-warehouse):
   *   number → existencias reales (0 = agotado);
   *   null   → fuera del sistema o clave no capturada → disponible/ilimitado.
   */
  stock: number | null;
  /** Clave del SKU base (prenda+color+talla) al que descuenta esta variación. */
  baseSku?: string | null;
}

export interface Review {
  id: string;
  name: string;
  rating: number;
  comment: string;
  date: string;
  /** Fotos que subió el cliente (solo en reseñas aprobadas). */
  photos?: { full: string; thumb: string }[];
}

export interface Product {
  id: string;
  databaseId?: number;
  name: string;
  sku: string;
  price: number;
  /** Precio regular (sin oferta); en variables, el del rango más barato */
  regularPrice?: number;
  description: string;
  categories: string[];
  tags: string[];
  images: string[];
  /**
   * srcset de cada imagen (mismo índice que images) con los tamaños
   * intermedios de WordPress; '' o ausente si no hay (API anterior).
   */
  imageSrcsets?: string[];
  type: 'simple' | 'variable';
  variations: Variation[];
  rating: number;
  salesCount: number;
  reviews?: Review[];
  /** Tarjeta de regalo (plugin Nakama Gift Cards): sin tallas, producción ni envío. */
  isGiftCard?: boolean;
  /** Snapshot público del DROP, conservado también al añadir al carrito. */
  drop?: DropCampaign;
}

export interface Category {
  slug: string;
  name: string;
}
