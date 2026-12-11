import type { Metadata } from 'next';
import { cache } from 'react';
import ProductLoader from '../../product/ProductLoader';
import { apiFetchProductBySlug, apiFetchProductSlugs } from '@/lib/products-api';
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

  return (
    <>
      {product && (
        <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdScript(buildProductJsonLd(product)) }} />
      )}
      <ProductLoader slug={slug} initialProduct={product ?? undefined} />
    </>
  );
}
