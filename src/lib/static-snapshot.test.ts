import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  fetchSiteConfig,
  productListSnapshotName,
  resetSnapshotCacheForTests,
  siteConfigSection,
} from './static-snapshot';
import { apiFetchProducts } from './products-api';

describe('productListSnapshotName', () => {
  it('asigna archivo solo a los listados fijos que publica WordPress', () => {
    expect(productListSnapshotName({ orderby: 'sales', limit: 20 })).toBe('products-bestsellers');
    expect(productListSnapshotName({ category: 'gorras', limit: 12 })).toBe('products-home-gorras');
    expect(productListSnapshotName({ category: 'lisas', limit: 16 })).toBe('products-store-lisas');
    expect(productListSnapshotName({ limit: 16 })).toBe('products-store-all');
  });

  it('deja en el REST las búsquedas, etiquetas, páginas siguientes y otros límites', () => {
    expect(productListSnapshotName({ search: 'luffy', limit: 6 })).toBeNull();
    expect(productListSnapshotName({ tag: 'one-piece', limit: 16 })).toBeNull();
    expect(productListSnapshotName({ limit: 16, after: '16' })).toBeNull();
    expect(productListSnapshotName({ category: 'one-piece', limit: 12 })).toBeNull();
    expect(productListSnapshotName({ category: 'bordados', limit: 24, orderby: 'sales' })).toBeNull();
    expect(productListSnapshotName({ limit: 100 })).toBeNull();
  });
});

describe('site-config', () => {
  beforeEach(() => resetSnapshotCacheForTests());
  afterEach(() => vi.unstubAllGlobals());

  it('comparte una sola petición entre todos los consumidores', async () => {
    const fetchMock = vi.fn().mockResolvedValue(Response.json({ maintenance: { maintenanceMode: false } }));
    vi.stubGlobal('fetch', fetchMock);

    await Promise.all([fetchSiteConfig(), fetchSiteConfig(), fetchSiteConfig()]);

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock.mock.calls[0][0]).toMatch(/\/wp-content\/uploads\/nakama-cache\/site-config\.json$/);
  });

  it('usa la sección del snapshot sin llamar al respaldo', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({ hero: { home: { mode: 'video' } } })));
    const fallback = vi.fn();

    await expect(siteConfigSection('hero', fallback)).resolves.toEqual({ home: { mode: 'video' } });
    expect(fallback).not.toHaveBeenCalled();
  });

  it('vuelve al REST si el snapshot no existe o no trae la sección', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('', { status: 404 })));
    const fallback = vi.fn().mockResolvedValue({ maintenanceMode: true });

    await expect(siteConfigSection('maintenance', fallback)).resolves.toEqual({ maintenanceMode: true });
    expect(fallback).toHaveBeenCalledTimes(1);
  });
});

describe('apiFetchProducts con snapshot', () => {
  afterEach(() => vi.unstubAllGlobals());

  const product = { id: 'ace', name: 'Ace', type: 'simple', variations: [], images: [], categories: [], tags: [] };

  it('lee los más vendidos del archivo estático', async () => {
    const fetchMock = vi.fn().mockResolvedValue(Response.json({ products: [product], pageInfo: { hasNextPage: false, endCursor: null } }));
    vi.stubGlobal('fetch', fetchMock);

    const result = await apiFetchProducts({ orderby: 'sales', limit: 20 });

    expect(result.products.map(p => p.id)).toEqual(['ace']);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock.mock.calls[0][0]).toContain('/nakama-cache/products-bestsellers.json');
  });

  it('consulta el REST cuando el snapshot falta o viene vacío', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json({ products: [] }))
      .mockResolvedValueOnce(Response.json({ products: [product] }));
    vi.stubGlobal('fetch', fetchMock);

    const result = await apiFetchProducts({ category: 'gorras', limit: 12 });

    expect(result.products.map(p => p.id)).toEqual(['ace']);
    expect(fetchMock.mock.calls[1][0]).toContain('rest_route=/nakama/v1/products&limit=12&offset=0&category=gorras');
  });

  it('las búsquedas van directo al REST', async () => {
    const fetchMock = vi.fn().mockResolvedValue(Response.json({ products: [product] }));
    vi.stubGlobal('fetch', fetchMock);

    await apiFetchProducts({ search: 'ace', limit: 6 });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock.mock.calls[0][0]).toContain('rest_route=/nakama/v1/products');
  });
});
