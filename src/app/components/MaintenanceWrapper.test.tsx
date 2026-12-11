import React from 'react';
import { act, render, screen } from '@testing-library/react';
import { renderToString } from 'react-dom/server';
import { afterEach, describe, expect, it, vi } from 'vitest';
import MaintenanceWrapper from './MaintenanceWrapper';
import { resetSnapshotCacheForTests } from '@/lib/static-snapshot';

const { useAuth, usePathname } = vi.hoisted(() => ({ useAuth: vi.fn(), usePathname: vi.fn() }));

vi.mock('../context/AuthContext', () => ({ useAuth }));
vi.mock('next/navigation', () => ({ usePathname }));

describe('MaintenanceWrapper', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
    resetSnapshotCacheForTests();
  });

  it.each([
    '/', '/store/', '/ropa-anime/', '/ropa-anime/playeras/', '/ropa-anime/sudaderas/',
    '/cotizador/', '/faq/', '/guia-de-tallas/', '/promociones/', '/drops/', '/producto/luffy-gear-5/',
  ])('incluye el contenido público de %s en el HTML inicial', (path) => {
    useAuth.mockReturnValue({ user: null, isAdmin: false, isLoading: true });
    usePathname.mockReturnValue(path);

    const html = renderToString(<MaintenanceWrapper><h1>Ropa de anime</h1></MaintenanceWrapper>);

    expect(html).toContain('<h1>Ropa de anime</h1>');
  });

  it('espera la comprobación de sesión en las páginas de cuenta', () => {
    useAuth.mockReturnValue({ user: null, isAdmin: false, isLoading: true });
    usePathname.mockReturnValue('/mi-cuenta/');

    const html = renderToString(<MaintenanceWrapper><h1>Mi cuenta</h1></MaintenanceWrapper>);

    expect(html).toContain('Cargando tripulación');
    expect(html).not.toContain('<h1>Mi cuenta</h1>');
  });

  it('sustituye el catálogo por el aviso cuando WordPress confirma el mantenimiento', async () => {
    useAuth.mockReturnValue({ user: null, isAdmin: false, isLoading: false });
    usePathname.mockReturnValue('/ropa-anime/');
    vi.stubGlobal('location', new URL('https://nakamabordados.com/ropa-anime/'));
    let respond!: (response: Response) => void;
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((resolve) => { respond = resolve; })));

    render(<MaintenanceWrapper><h1>Ropa de anime</h1></MaintenanceWrapper>);
    expect(screen.getByRole('heading', { name: 'Ropa de anime' })).toBeVisible();

    await act(async () => {
      respond(Response.json({ maintenance: { maintenanceMode: true, message: 'Volvemos en una hora' } }));
    });

    expect(screen.queryByRole('heading', { name: 'Ropa de anime' })).toBeNull();
    expect(screen.getByText('Volvemos en una hora')).toBeVisible();
  });

  it('consulta el REST de mantenimiento si aún no hay snapshot publicado', async () => {
    useAuth.mockReturnValue({ user: null, isAdmin: false, isLoading: false });
    usePathname.mockReturnValue('/ropa-anime/');
    vi.stubGlobal('location', new URL('https://nakamabordados.com/ropa-anime/'));
    const fetchMock = vi.fn((url: string) => Promise.resolve(
      url.includes('/nakama-cache/')
        ? new Response('', { status: 404 })
        : Response.json({ maintenanceMode: true, message: 'Mantenimiento desde el REST' }),
    ));
    vi.stubGlobal('fetch', fetchMock);

    await act(async () => {
      render(<MaintenanceWrapper><h1>Ropa de anime</h1></MaintenanceWrapper>);
    });

    expect(screen.getByText('Mantenimiento desde el REST')).toBeVisible();
    expect(fetchMock.mock.calls[1][0]).toContain('rest_route=/nakama/v1/maintenance');
  });
});
