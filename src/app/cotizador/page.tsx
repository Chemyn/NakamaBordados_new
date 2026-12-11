import { pageMetadata } from '@/lib/seo';
import CotizadorPage from './CotizadorClient';

export const metadata = pageMetadata({
  title: 'Cotiza tu bordado personalizado | Nakama Bordados',
  description: 'Cotiza playeras, sudaderas, gorras y parches bordados con tu propio diseño. Elige la prenda, sube tu logo o ilustración y recibe tu cotización en línea.',
  path: '/cotizador/',
});

export default function Page() {
  return <CotizadorPage />;
}
