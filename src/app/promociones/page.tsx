import { pageMetadata } from '@/lib/seo';
import PromocionesPage from './PromocionesClient';

export const metadata = pageMetadata({
  title: 'Promociones vigentes en ropa de anime | Nakama Bordados',
  description: 'Descuento de bienvenida en tus primeras compras, envío gratis desde $1,500, meses sin intereses y 5% extra por transferencia en Nakama Bordados.',
  path: '/promociones/',
});

export default function Page() {
  return <PromocionesPage />;
}
