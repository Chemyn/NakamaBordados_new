/**
 * Tracking del frontend: Google Analytics 4 (gtag.js) + Meta Pixel (fbevents).
 *
 * El sitio es headless: Site Kit y el plugin del Pixel en WordPress solo
 * inyectan sus scripts en páginas renderizadas por WP (el checkout); el resto
 * del tráfico pasa por este export estático, así que los tags se cargan aquí
 * (componente Analytics) con los MISMOS IDs. WooCommerce envía Purchase
 * desde WordPress al pasar un pedido a Procesando.
 */

export const GA_MEASUREMENT_ID = 'G-J7J9RPGN9R';
export const FB_PIXEL_ID = '300714283117069';
export const ANALYTICS_READY_EVENT = 'nakama:analytics-ready';

declare global {
  interface Window {
    dataLayer?: unknown[];
    gtag?: (...args: unknown[]) => void;
    fbq?: (...args: unknown[]) => void;
  }
}

/**
 * Solo se mide en producción (mismo patrón que apiOrigin): en localhost/dev
 * los scripts ni se cargan, para no contaminar los datos de GA4 y del Pixel.
 */
export function isTrackingHost(): boolean {
  return (
    typeof window !== 'undefined' &&
    /(^|\.)nakamabordados\.com$/i.test(window.location.hostname)
  );
}

export interface TrackedProduct {
  id: string | number;
  name: string;
  price: number;
  currency?: string;
  quantity?: number;
  contentType?: 'product' | 'product_group';
}

export interface TrackedPurchase {
  orderId: string | number;
  value: number;
  currency?: string;
  contentIds?: Array<string | number>;
}

const purchaseMemoryFallback = new Set<string>();

function purchaseStorageKey(orderId: string): string {
  return `nakama:meta-purchase:${orderId}`;
}

function wasPurchaseTracked(key: string): boolean {
  try {
    return window.localStorage.getItem(key) === '1' || purchaseMemoryFallback.has(key);
  } catch {
    return purchaseMemoryFallback.has(key);
  }
}

function rememberPurchase(key: string): void {
  try {
    window.localStorage.setItem(key, '1');
  } catch {
    purchaseMemoryFallback.add(key);
  }
}

/** page_view (GA4) + PageView (Pixel) en cada navegación, incluida la inicial. */
export function trackPageView(url: string): void {
  try {
    window.gtag?.('event', 'page_view', { page_path: url });
    window.fbq?.('track', 'PageView');
  } catch {
    // El tracking nunca debe romper la navegación.
  }
}

/** view_item (GA4) + ViewContent (Pixel) al abrir una página de producto. */
export function trackViewContent(product: TrackedProduct): void {
  try {
    const currency = product.currency || 'MXN';
    window.gtag?.('event', 'view_item', {
      currency,
      value: product.price,
      items: [
        {
          item_id: String(product.id),
          item_name: product.name,
          price: product.price,
        },
      ],
    });
    window.fbq?.('track', 'ViewContent', {
      content_ids: [String(product.id)],
      content_name: product.name,
      content_type: product.contentType || 'product',
      value: product.price,
      currency,
    });
  } catch {
    // El tracking nunca debe romper la página.
  }
}

/** add_to_cart (GA4) + AddToCart (Pixel) al agregar un item al carrito. */
export function trackAddToCart(product: TrackedProduct): void {
  try {
    const currency = product.currency || 'MXN';
    const quantity = product.quantity || 1;
    window.gtag?.('event', 'add_to_cart', {
      currency,
      value: product.price * quantity,
      items: [
        {
          item_id: String(product.id),
          item_name: product.name,
          price: product.price,
          quantity,
        },
      ],
    });
    window.fbq?.('track', 'AddToCart', {
      content_ids: [String(product.id)],
      content_name: product.name,
      content_type: product.contentType || 'product',
      value: product.price * quantity,
      currency,
    });
  } catch {
    // El tracking nunca debe romper el carrito.
  }
}

export interface TrackedCheckout {
  value: number;
  currency?: string;
  items: TrackedProduct[];
}

/** begin_checkout (GA4) + InitiateCheckout (Pixel) justo antes de ir al checkout de WooCommerce. */
export function trackInitiateCheckout(checkout: TrackedCheckout): void {
  try {
    const currency = checkout.currency || 'MXN';
    const items = checkout.items.map(item => ({
      item_id: String(item.id),
      item_name: item.name,
      price: item.price,
      quantity: item.quantity || 1,
    }));
    window.gtag?.('event', 'begin_checkout', { currency, value: checkout.value, items });
    window.fbq?.('track', 'InitiateCheckout', {
      content_ids: items.map(item => item.item_id),
      content_type: 'product',
      num_items: items.reduce((sum, item) => sum + item.quantity, 0),
      value: checkout.value,
      currency,
    });
  } catch {
    // El tracking nunca debe bloquear el checkout.
  }
}

/** generate_lead (GA4) + Lead (Pixel) cuando se registra una cotización del cotizador. */
export function trackLead(lead: { folio: string; product: string }): void {
  try {
    window.gtag?.('event', 'generate_lead', { lead_source: 'cotizador', quote_folio: lead.folio, quote_product: lead.product });
    // Mismo ID que el Lead de servidor (nakama-meta-purchase.php) para que Meta los deduplique.
    window.fbq?.(
      'track',
      'Lead',
      { content_name: `Cotización ${lead.product}`, content_category: 'cotizador' },
      { eventID: `nakama-lead-${lead.folio}` },
    );
  } catch {
    // El tracking nunca debe romper el cotizador.
  }
}

/** search (GA4) + Search (Pixel) para saber qué anime y diseños busca la gente. */
export function trackSearch(term: string, resultsCount: number): void {
  const searchTerm = term.trim();
  if (searchTerm.length < 3) return;
  try {
    window.gtag?.('event', 'search', { search_term: searchTerm, results_count: resultsCount });
    window.fbq?.('track', 'Search', { search_string: searchTerm });
  } catch {
    // El tracking nunca debe romper la búsqueda.
  }
}

/** view_item_list (GA4): rendimiento de cada colección o categoría del catálogo. */
export function trackViewItemList(listName: string, products: TrackedProduct[]): void {
  if (products.length === 0) return;
  try {
    window.gtag?.('event', 'view_item_list', {
      item_list_name: listName,
      items: products.map((product, index) => ({
        item_id: String(product.id),
        item_name: product.name,
        price: product.price,
        index,
      })),
    });
  } catch {
    // El tracking nunca debe romper el catálogo.
  }
}

/** Respaldo autorizado por WooCommerce para una compra en Procesando. */
export function trackPurchase(purchase: TrackedPurchase): void {
  try {
    const orderId = String(purchase.orderId).trim();
    const value = Number(purchase.value);
    if (!orderId || !Number.isFinite(value) || typeof window.fbq !== 'function') return;

    const contentIds = (purchase.contentIds || []).map(id => String(id).trim()).filter(Boolean);

    const storageKey = purchaseStorageKey(orderId);
    if (wasPurchaseTracked(storageKey)) return;

    window.fbq(
      'track',
      'Purchase',
      {
        value,
        currency: (purchase.currency || 'MXN').toUpperCase(),
        order_id: orderId,
        ...(contentIds.length ? { content_ids: contentIds, content_type: 'product' } : {}),
      },
      { eventID: `nakama-purchase-${orderId}` },
    );
    rememberPurchase(storageKey);
  } catch {
    // El tracking nunca debe romper la confirmación del pedido.
  }
}
