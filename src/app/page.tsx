import type { Metadata } from 'next';
import HomeClientPage from './HomeClientPage';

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

export default function HomePage() {
  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, '\\u003c') }}
      />
      <HomeClientPage bestSellers={[]} />
    </>
  );
}
