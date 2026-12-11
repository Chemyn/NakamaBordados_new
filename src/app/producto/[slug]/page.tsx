import type { Metadata } from 'next';
import { cache } from 'react';
import ProductLoader from '../../product/ProductLoader';
import type { Product } from '@/types/product';
import { apiFetchAllProducts, apiFetchProductBySlug, apiFetchProductSlugs } from '@/lib/products-api';
import { catalogCollections, MIN_COLLECTION_PRODUCTS, summarizeCollection } from '../../ropa-anime/anime-collections';
import {
  buildProductDescription,
  buildProductJsonLd,
  buildProductTitle,
  isStaticProductSlug,
  jsonLdScript,
  productPath,
} from '@/lib/product-seo';
import { pageMetadata } from '@/lib/seo';

// Export estático: solo existen las fichas generadas en el build. Los
// productos nuevos usan /product/?id= hasta la siguiente compilación diaria.
export const dynamicParams = false;

type Params = { params: Promise<{ slug: string }> };

// Una sola petición por producto para la metadata y la página.
const getProduct = cache(apiFetchProductBySlug);

// Colección por anime publicada a la que pertenece el producto (para la ruta de navegación).
const getPublishedAnimeCollections = cache(async () => {
  const catalog = await apiFetchAllProducts();
  return catalogCollections.filter(
    collection => collection.kind === 'anime' && summarizeCollection(collection, catalog).products.length >= MIN_COLLECTION_PRODUCTS,
  );
});

async function collectionFor(product: Product) {
  const collection = (await getPublishedAnimeCollections()).find(candidate => candidate.matches(product));
  return collection ? { name: collection.name, path: `/ropa-anime/${collection.slug}/` } : undefined;
}

export async function generateStaticParams() {
  const slugs = await apiFetchProductSlugs();
  // Sin catálogo no se publica: el despliegue por FTP borraría las fichas.
  if (slugs.length === 0) {
    throw new Error('El API de productos no devolvió slugs: se cancela el build para no borrar las fichas publicadas.');
  }
  return slugs.filter(isStaticProductSlug).map(slug => ({ slug }));
}

export async function generateMetadata({ params }: Params): Promise<Metadata> {
  const { slug } = await params;
  const product = await getProduct(slug);
  if (!product) {
    return { title: 'Ropa de anime | Nakama Bordados', alternates: { canonical: productPath(slug) } };
  }
  return pageMetadata({
    title: buildProductTitle(product),
    description: buildProductDescription(product),
    path: productPath(slug),
    image: product.images[0],
  });
}

export default async function ProductoPage({ params }: Params) {
  const { slug } = await params;
  const product = await getProduct(slug);
  const collection = product ? await collectionFor(product) : undefined;

  return (
    <>
      {product && (
        <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdScript(buildProductJsonLd(product, collection)) }} />
      )}
      <ProductLoader slug={slug} initialProduct={product ?? undefined} />
    </>
  );
}
