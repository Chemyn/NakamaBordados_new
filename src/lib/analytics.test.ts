import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { trackInitiateCheckout, trackLead, trackSearch, trackViewItemList } from './analytics';

describe('eventos del embudo', () => {
  const gtag = vi.fn();
  const fbq = vi.fn();

  beforeEach(() => {
    window.gtag = gtag;
    window.fbq = fbq;
  });

  afterEach(() => {
    gtag.mockReset();
    fbq.mockReset();
    delete window.gtag;
    delete window.fbq;
  });

  it('envía begin_checkout e InitiateCheckout con artículos y valor', () => {
    trackInitiateCheckout({
      value: 980,
      items: [
        { id: 10, name: 'Gojo', price: 490, quantity: 1 },
        { id: 11, name: 'Luffy', price: 245, quantity: 2 },
      ],
    });

    expect(gtag).toHaveBeenCalledWith('event', 'begin_checkout', expect.objectContaining({ currency: 'MXN', value: 980 }));
    expect(fbq).toHaveBeenCalledWith('track', 'InitiateCheckout', expect.objectContaining({
      content_ids: ['10', '11'],
      num_items: 3,
      value: 980,
    }));
  });

  it('envía generate_lead y Lead al registrar una cotización', () => {
    trackLead({ folio: 'NK-1234', product: 'gorras' });

    expect(gtag).toHaveBeenCalledWith('event', 'generate_lead', expect.objectContaining({ quote_folio: 'NK-1234' }));
    expect(fbq).toHaveBeenCalledWith(
      'track',
      'Lead',
      expect.objectContaining({ content_category: 'cotizador' }),
      { eventID: 'nakama-lead-NK-1234' },
    );
  });

  it('solo mide búsquedas de 3 caracteres o más', () => {
    trackSearch('  go ', 0);
    expect(gtag).not.toHaveBeenCalled();

    trackSearch('jujutsu', 6);
    expect(gtag).toHaveBeenCalledWith('event', 'search', { search_term: 'jujutsu', results_count: 6 });
    expect(fbq).toHaveBeenCalledWith('track', 'Search', { search_string: 'jujutsu' });
  });

  it('no envía listas vacías y numera los artículos de una lista', () => {
    trackViewItemList('Tienda: todas', []);
    expect(gtag).not.toHaveBeenCalled();

    trackViewItemList('Tienda: bordados', [{ id: 'a', name: 'A', price: 1 }, { id: 'b', name: 'B', price: 2 }]);
    expect(gtag).toHaveBeenCalledWith('event', 'view_item_list', expect.objectContaining({
      item_list_name: 'Tienda: bordados',
      items: [expect.objectContaining({ item_id: 'a', index: 0 }), expect.objectContaining({ item_id: 'b', index: 1 })],
    }));
  });

  it('nunca lanza si el tag falla', () => {
    window.gtag = () => { throw new Error('bloqueado'); };
    expect(() => trackSearch('naruto', 1)).not.toThrow();
  });
});
