import type { Metadata } from 'next';

const title = 'Tienda de ropa de anime | Nakama Bordados';
const description = 'Compra ropa de anime en Nakama Bordados. Explora playeras, sudaderas y gorras con diseños bordados, estampados o combinados.';

export const metadata: Metadata = {
  title,
  description,
  alternates: { canonical: '/store/' },
  openGraph: {
    title,
    description,
    url: '/store/',
    siteName: 'Nakama Bordados',
    locale: 'es_MX',
    type: 'website',
    images: ['/og-banner.png'],
  },
  twitter: { card: 'summary_large_image', title, description, images: ['/og-banner.png'] },
};

export default function StoreLayout({ children }: { children: React.ReactNode }) {
  return children;
}
