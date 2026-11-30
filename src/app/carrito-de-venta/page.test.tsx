import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SalesCartPage from './page';

const mocks = vi.hoisted(() => ({
  auth: { user: null as null | { id: string }, authToken: null as string | null, isLoading: false },
  seedWpSession: vi.fn<() => Promise<boolean>>(),
}));

vi.mock('../context/AuthContext', () => ({ useAuth: () => mocks.auth }));
vi.mock('@/lib/wp-sso', () => ({ seedWpSession: mocks.seedWpSession }));
vi.mock('@/lib/api-host', () => ({ apiOrigin: () => 'https://nakamabordados.com' }));

const saleLink = `42.${'a'.repeat(64)}`;

describe('Sales cart link', () => {
  beforeEach(() => {
    sessionStorage.clear();
    window.history.replaceState(null, '', `/carrito-de-venta/#enlace=${saleLink}`);
    mocks.auth.user = null;
    mocks.auth.authToken = null;
    mocks.seedWpSession.mockReset();
  });

  afterEach(() => vi.unstubAllGlobals());

  it('asks the recipient to sign in and keeps the link in the tab', () => {
    render(<SalesCartPage />);
    const signIn = screen.getByRole('link', { name: 'Iniciar sesión' });
    const destination = new URL(signIn.getAttribute('href')!, window.location.origin);
    expect(destination.pathname.replace(/\/$/, '')).toBe('/mi-cuenta');
    expect(destination.searchParams.get('return')).toBe('/carrito-de-venta/');
    fireEvent.click(signIn);
    expect(sessionStorage.getItem('nakama-sales-cart-link')).toBe(saleLink);
    expect(mocks.seedWpSession).not.toHaveBeenCalled();
  });

  it('waits for explicit consent and a valid WooCommerce session before opening the cart', async () => {
    mocks.auth.user = { id: 'customer' };
    mocks.auth.authToken = 'token-from-nakama';
    mocks.seedWpSession.mockResolvedValue(false);
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    render(<SalesCartPage />);

    expect(mocks.seedWpSession).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Revisar y pagar' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('No pudimos iniciar tu sesión de pago');
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('uses the saved link after signing in and shows a rejected ownership check', async () => {
    window.history.replaceState(null, '', '/carrito-de-venta/');
    sessionStorage.setItem('nakama-sales-cart-link', saleLink);
    mocks.auth.user = { id: 'customer' };
    mocks.auth.authToken = 'token-from-nakama';
    mocks.seedWpSession.mockResolvedValue(true);
    const fetchMock = vi.fn().mockResolvedValue({
      ok: false,
      json: async () => ({ message: 'El enlace corresponde a otra cuenta.' }),
    });
    vi.stubGlobal('fetch', fetchMock);
    render(<SalesCartPage />);

    fireEvent.click(screen.getByRole('button', { name: 'Revisar y pagar' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('El enlace corresponde a otra cuenta.');
    expect(fetchMock).toHaveBeenCalledWith(
      'https://nakamabordados.com/?rest_route=/nakama/v1/sales-cart/open',
      expect.objectContaining({ method: 'POST', body: JSON.stringify({ token: saleLink }) }),
    );
  });
});
