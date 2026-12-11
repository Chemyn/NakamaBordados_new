import { pageMetadata } from '@/lib/seo';
import SizeGuidePage from './SizeGuideClient';

export const metadata = pageMetadata({
  title: 'Guía de tallas: playeras, oversize y sudaderas | Nakama Bordados',
  description: 'Consulta las medidas de nuestras playeras clásicas, oversize, sudaderas y hoodies, y elige la talla correcta antes de pedir tu prenda bordada.',
  path: '/guia-de-tallas/',
});

export default function Page() {
  return <SizeGuidePage />;
}
