import { pageMetadata } from '@/lib/seo';
import DropsClient from './DropsClient';

export const metadata = pageMetadata({
  title: 'Drops y preventas de ropa de anime | Nakama Bordados',
  description: 'Lanzamientos programados de Nakama Bordados: aparta en preventa los nuevos diseños bordados de anime antes de que se agoten.',
  path: '/drops/',
});

export default function DropsPage() {
  return <DropsClient />;
}
