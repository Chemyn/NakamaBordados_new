import type { Metadata } from 'next';
import HomeClientPage from './HomeClientPage';
import { apiFetchProducts } from '@/lib/products-api';
import { readHeroMedia, type HomeHeroResponse } from './home-hero-media';
import type { HomeHeroMedia } from './components/home/ScrollytellingHero';
import type { Product } from '@/types/product';

const title = 'Nakama Bordados | Ropa de anime en México';
const description = 'Tienda mexicana de ropa de anime. Encuentra playeras, sudaderas, gorras y diseños bordados o estampados. También puedes cotizar tu propio diseño.';

export const metadata: Metadata = {
  title,
  description,
  openGraph: {
    title,
    description,
    url: '/',
    siteName: 'Nakama Bordados',
    // PNG en lugar del .avif anterior: WhatsApp/Facebook/Twitter no muestran
    // preview con AVIF. Banner servido desde public/ (og-banner.png).
    images: [
      {
        url: 'https://nakamabordados.com/og-banner.png',
        width: 1280,
        height: 720,
        alt: 'Nakama Bordados - Streetwear Anime',
      },
    ],
    locale: 'es_MX',
    type: 'website',
  },
  twitter: {
    card: 'summary_large_image',
    title,
    description,
    images: ['https://nakamabordados.com/og-banner.png'],
  },
  alternates: {
    canonical: '/',
  },
};

const jsonLd = {
  '@context': 'https://schema.org',
  '@graph': [
    {
      '@type': 'WebSite',
      '@id': 'https://nakamabordados.com/#website',
      name: 'Nakama Bordados',
      alternateName: 'NakamaBordados',
      url: 'https://nakamabordados.com/',
      inLanguage: 'es-MX',
      publisher: { '@id': 'https://nakamabordados.com/#store' },
    },
    {
      '@type': 'OnlineStore',
      '@id': 'https://nakamabordados.com/#store',
      name: 'Nakama Bordados',
      alternateName: 'NakamaBordados',
      url: 'https://nakamabordados.com/',
      logo: 'https://nakamabordados.com/logo.png',
      description,
      address: { '@type': 'PostalAddress', addressCountry: 'MX' },
      sameAs: [
        'https://www.instagram.com/nakama_bordados/',
        'https://www.facebook.com/Nakamabordados',
        'https://www.tiktok.com/@nakamabordados',
      ],
    },
  ],
};

const WP_ORIGIN = process.env.NEXT_PUBLIC_WP_REST_URL || 'https://nakamabordados.com';

/**
 * Hero de la portada en el build: el HTML ya trae el carrusel (LCP) y el
 * cliente solo confirma si cambió. undefined si WordPress no responde.
 */
async function buildHeroSources(): Promise<HomeHeroMedia | undefined> {
  try {
    const res = await fetch(`${WP_ORIGIN}/?rest_route=/nakama/v1/hero-config`, { signal: AbortSignal.timeout(15000) });
    if (!res.ok) return undefined;
    return readHeroMedia((await res.json()) as HomeHeroResponse);
  } catch {
    return undefined;
  }
}

/**
 * Versión ligera para la tarjeta del carrusel: primera imagen y solo las
 * variaciones que definen el precio "desde/hasta" y el descuento. El cliente
 * reemplaza la lista completa al refrescar.
 */
function cardProduct(product: Product): Product {
  const variations = product.variations || [];
  const byPrice = [...variations].sort((a, b) => a.price - b.price);
  const priceVariations = byPrice.length > 1 ? [byPrice[0], byPrice[byPrice.length - 1]] : byPrice;
  return {
    ...product,
    description: '',
    reviews: [],
    images: product.images.slice(0, 1),
    imageSrcsets: product.imageSrcsets?.slice(0, 1),
    variations: priceVariations.map(v => ({
      id: v.id,
      sku: v.sku,
      price: v.price,
      regularPrice: v.regularPrice,
      attributes: {},
      stock: v.stock,
    })),
  };
}

export default async function HomePage() {
  // Más vendidos horneados en el build diario: aparecen en el HTML sin esperar
  // al API. Si falla, la portada los pide en el navegador como antes.
  const [bestSellersResult, heroSources] = await Promise.all([
    apiFetchProducts({ orderby: 'sales', limit: 20 }),
    buildHeroSources(),
  ]);
  const bestSellers = [...bestSellersResult.products]
    .sort((a, b) => (b.salesCount || 0) - (a.salesCount || 0))
    .slice(0, 20)
    .map(cardProduct);

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, '\\u003c') }}
      />
      <HomeClientPage bestSellers={bestSellers} heroSources={heroSources} />
    </>
  );
}
