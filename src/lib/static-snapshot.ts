/**
 * Snapshots JSON estáticos publicados por WordPress (módulo
 * nakama-static-snapshots.php de Nakama Checkout Tools) en
 * /wp-content/uploads/nakama-cache/.
 *
 * Un endpoint REST arranca WordPress completo (~1 s); el mismo dato servido
 * como archivo estático tarda ~0.1 s. Se usan para lo que pide cada visita:
 * modo mantenimiento, hero, categorías del menú, más vendidos y la primera
 * página de las filas de la portada/tienda. Si el archivo no existe o falla,
 * cada consumidor vuelve al REST de siempre.
 */
import { apiOrigin } from '@/lib/api-host';

const SNAPSHOT_PATH = '/wp-content/uploads/nakama-cache';
/** Igual que el max-age del .htaccess: un cambio se ve en ~1 minuto. */
const SITE_CONFIG_TTL_MS = 60_000;

/**
 * Categorías con snapshot de portada (12 productos) y de tienda (16).
 * Debe coincidir con nakama_snapshot_home_categories() en PHP.
 */
export const SNAPSHOT_CATEGORIES = [
  'bordados',
  'bordado-con-estampado',
  'estampados',
  'gorras',
  'lisas',
  'variedad',
] as const;

export interface SiteConfigSnapshot {
  generatedAt?: string;
  maintenance?: unknown;
  hero?: unknown;
  categories?: unknown;
}

export type SiteConfigSection = 'maintenance' | 'hero' | 'categories';

function snapshotUrl(name: string): string {
  const base = process.env.NEXT_PUBLIC_WP_REST_URL || apiOrigin();
  return `${base}${SNAPSHOT_PATH}/${name}.json`;
}

/**
 * Lee un snapshot. Solo en el navegador: en el build se consulta el REST
 * para hornear el dato más reciente. null si no existe o falla.
 */
export async function fetchSnapshot<T>(name: string): Promise<T | null> {
  if (typeof window === 'undefined' || !/^[a-z0-9-]+$/.test(name)) return null;
  try {
    const res = await fetch(snapshotUrl(name));
    if (!res.ok) return null;
    return (await res.json()) as T;
  } catch {
    return null;
  }
}

let siteConfig: { promise: Promise<SiteConfigSnapshot | null>; at: number } | null = null;

/** site-config.json compartido por Navbar, mantenimiento y hero (una petición). */
export function fetchSiteConfig(): Promise<SiteConfigSnapshot | null> {
  const now = Date.now();
  if (!siteConfig || now - siteConfig.at > SITE_CONFIG_TTL_MS) {
    siteConfig = { promise: fetchSnapshot<SiteConfigSnapshot>('site-config'), at: now };
  }
  return siteConfig.promise;
}

/**
 * Una sección de site-config.json o, si el snapshot no la trae, el respaldo
 * (normalmente el endpoint REST equivalente).
 */
export async function siteConfigSection<T>(
  section: SiteConfigSection,
  fallback: () => Promise<T | null>,
): Promise<T | null> {
  const config = await fetchSiteConfig();
  const value = config?.[section];
  if (value !== undefined && value !== null) return value as T;
  return fallback();
}

/** Parámetros del listado de productos que tienen snapshot. */
export interface ProductListQuery {
  limit?: number;
  after?: string | null;
  category?: string;
  search?: string;
  tag?: string;
  orderby?: 'sales';
}

/**
 * Nombre del snapshot para un listado, o null si esa consulta no tiene
 * archivo (búsquedas, etiquetas, páginas siguientes u otros límites).
 */
export function productListSnapshotName(query: ProductListQuery): string | null {
  const { limit = 20, after, category, search, tag, orderby } = query;
  if (search || tag || (after && after !== '0')) return null;
  if (orderby === 'sales') {
    return !category && limit === 20 ? 'products-bestsellers' : null;
  }
  if (!category) return limit === 16 ? 'products-store-all' : null;
  if (!(SNAPSHOT_CATEGORIES as readonly string[]).includes(category)) return null;
  if (limit === 12) return `products-home-${category}`;
  if (limit === 16) return `products-store-${category}`;
  return null;
}

/** Solo para pruebas: olvida el site-config memorizado. */
export function resetSnapshotCacheForTests() {
  siteConfig = null;
}
