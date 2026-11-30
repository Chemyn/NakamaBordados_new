'use client';

import { useState, useSyncExternalStore } from 'react';
import Link from 'next/link';
import { useAuth } from '../context/AuthContext';
import { apiOrigin } from '@/lib/api-host';
import { seedWpSession } from '@/lib/wp-sso';

const salesCartStorageKey = 'nakama-sales-cart-link';

function subscribeToLink(onChange: () => void) {
  window.addEventListener('hashchange', onChange);
  return () => window.removeEventListener('hashchange', onChange);
}

function readLink() {
  const fromLink = new URLSearchParams(window.location.hash.slice(1)).get('enlace');
  if (fromLink) return fromLink;
  try {
    return sessionStorage.getItem(salesCartStorageKey) || '';
  } catch {
    return '';
  }
}

export default function SalesCartPage() {
  const link = useSyncExternalStore(subscribeToLink, readLink, () => '');
  const { user, authToken, isLoading } = useAuth();
  const [opening, setOpening] = useState(false);
  const [message, setMessage] = useState('');
  const validLink = /^[1-9]\d{0,17}\.[a-f0-9]{64}$/.test(link);

  async function openCheckout() {
    if (!authToken || opening || !validLink) return;
    setOpening(true);
    setMessage('');
    try {
      if (!await seedWpSession()) {
        throw new Error('No pudimos iniciar tu sesión de pago. Inténtalo de nuevo o vuelve a iniciar sesión.');
      }
      const origin = apiOrigin();
      const response = await fetch(`${origin}/?rest_route=/nakama/v1/sales-cart/open`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Authorization: `Bearer ${authToken}`, 'Content-Type': 'application/json' },
        body: JSON.stringify({ token: link }),
      });
      const data = await response.json();
      if (!response.ok || typeof data.checkoutUrl !== 'string') {
        throw new Error(typeof data.message === 'string' ? data.message : 'No pudimos abrir tu carrito.');
      }
      const checkout = new URL(data.checkoutUrl, origin);
      if (checkout.origin !== origin) throw new Error('No pudimos abrir la página de pago de Nakama.');
      try {
        sessionStorage.removeItem(salesCartStorageKey);
      } catch {
        // The link still works when browser storage is disabled.
      }
      window.location.assign(checkout.href);
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'No pudimos abrir tu carrito. Inténtalo de nuevo.');
      setOpening(false);
    }
  }

  return (
    <main className="nk-container" style={{ padding: 'clamp(110px, 18vh, 170px) 20px 72px' }}>
      <section className="nk-manga-border" style={{ maxWidth: 560, margin: '0 auto', padding: 'clamp(24px, 6vw, 42px)', background: 'var(--nk-bg-card)' }}>
        <h1 className="nk-section-title">Tu carrito de Nakama</h1>
        {isLoading ? (
          <p role="status">Comprobando tu sesión…</p>
        ) : !validLink ? (
          <p>Abre el enlace completo que te compartió Nakama.</p>
        ) : !user || !authToken ? (
          <>
            <p>Inicia sesión con la cuenta a la que se asignó esta compra.</p>
            <Link
              href="/mi-cuenta/?return=%2Fcarrito-de-venta%2F"
              className="nk-btn"
              onClick={(event) => {
                try {
                  sessionStorage.setItem(salesCartStorageKey, link);
                } catch {
                  event.preventDefault();
                  setMessage('Abre Mi cuenta en otra pestaña, inicia sesión y vuelve a este enlace.');
                }
              }}
            >
              Iniciar sesión
            </Link>
          </>
        ) : (
          <>
            <p>Revisa los artículos, confirma la entrega y elige cómo pagar en el checkout de Nakama.</p>
            <button className="nk-btn" type="button" disabled={opening} onClick={openCheckout}>
              {opening ? 'Abriendo tu carrito…' : 'Revisar y pagar'}
            </button>
          </>
        )}
        {message && <p role="alert" style={{ marginTop: 16 }}>{message}</p>}
      </section>
    </main>
  );
}
