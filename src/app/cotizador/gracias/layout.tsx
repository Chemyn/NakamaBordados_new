import type { Metadata } from 'next';

// Página de confirmación del cotizador: no aporta nada en buscadores.
export const metadata: Metadata = {
  title: 'Gracias por tu cotización | Nakama Bordados',
  robots: { index: false, follow: true },
};

export default function GraciasLayout({ children }: { children: React.ReactNode }) {
  return children;
}
