import { pageMetadata } from '@/lib/seo';
import FAQPage from './FaqClient';

export const metadata = pageMetadata({
  title: 'Preguntas frecuentes sobre pedidos y envíos | Nakama Bordados',
  description: 'Resuelve tus dudas sobre tiempos de entrega, envíos a todo México, rastreo de paquetes y cuidado de tus prendas bordadas de anime.',
  path: '/faq/',
});

export default function Page() {
  return <FAQPage />;
}
