import type { Metadata } from 'next';
import type { Product } from '@/types/product';

export const clothingCollections = {
  playeras: {
    path: '/ropa-anime/playeras/',
    title: 'Playeras de anime bordadas',
    intro: 'Encuentra playeras con bordados inspirados en el anime. Según el diseño, puedes elegir entre playera clásica y corte oversize.',
    fit: 'Si buscas un ajuste habitual, revisa las medidas de la playera clásica. Para un corte más holgado, comprueba si el diseño está disponible en oversize y compara el ancho con el de una playera que ya uses.',
    style: /\b(?:playeras?|t[\s-]?shirts?|oversize)\b/i,
  },
  sudaderas: {
    path: '/ropa-anime/sudaderas/',
    title: 'Sudaderas de anime bordadas',
    intro: 'Explora sudaderas y hoodies con diseños de anime bordados. Abre cada ficha para ver los cortes, colores y tallas disponibles para ese diseño.',
    fit: 'Si buscas una sudadera con capucha, elige Hoodie cuando aparezca entre los estilos. Para usarla sobre otra prenda, compara sus medidas con las de una sudadera que te quede cómoda.',
    style: /\b(?:sudaderas?|hoodies?)\b/i,
  },
} as const;

export type ClothingCollection = (typeof clothingCollections)[keyof typeof clothingCollections];

export function collectionMetadata({ title, intro, path }: ClothingCollection): Metadata {
  const pageTitle = `${title} en México | Nakama Bordados`;

  return {
    title: pageTitle,
    description: intro,
    alternates: { canonical: path },
    openGraph: { title: pageTitle, description: intro, url: path, siteName: 'Nakama Bordados', locale: 'es_MX', type: 'website', images: ['/og-banner.png'] },
    twitter: { card: 'summary_large_image', title: pageTitle, description: intro, images: ['/og-banner.png'] },
  };
}

export function productsForCollection(products: Product[], { style }: ClothingCollection) {
  return products.flatMap((product) => {
    const variations = product.variations ?? [];
    const getStyle = (variation: (typeof variations)[number]) => variation.attributes?.Estilo || variation.attributes?.Style;
    const matchingStyle = variations.find((variation) => style.test(getStyle(variation) ?? ''));

    if (!matchingStyle && (variations.some(getStyle) || !style.test(product.name))) return [];

    return [{ id: product.id, name: product.name, image: matchingStyle?.images?.[0] || product.images[0] }];
  }).slice(0, 8);
}
