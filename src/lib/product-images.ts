import type { Product } from '@/types/product';

type ImageSource = Pick<Product, 'images' | 'imageSrcsets' | 'variations'>;

/**
 * srcset de WordPress para una imagen de producto (de la galería o de una
 * variación). undefined si el API no lo trae: se muestra el original.
 */
export function productImageSrcset(product: ImageSource | null | undefined, url: string | null | undefined): string | undefined {
  if (!product || !url) return undefined;
  const index = product.images?.indexOf(url) ?? -1;
  if (index >= 0) return product.imageSrcsets?.[index] || undefined;
  for (const variation of product.variations || []) {
    const variationIndex = variation.images?.indexOf(url) ?? -1;
    if (variationIndex >= 0) return variation.imageSrcsets?.[variationIndex] || undefined;
  }
  return undefined;
}
