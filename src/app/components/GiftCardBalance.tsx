'use client';

import { useState } from 'react';
import { apiOrigin } from '@/lib/api-host';

type BalanceState = { kind: 'idle' } | { kind: 'loading' } | { kind: 'result'; ok: boolean; message: string };

/** "Consulta tu saldo": pregunta al plugin Nakama Gift Cards por el saldo de un código. */
export default function GiftCardBalance() {
  const [code, setCode] = useState('');
  const [state, setState] = useState<BalanceState>({ kind: 'idle' });

  const check = async (event: React.FormEvent) => {
    event.preventDefault();
    if (code.trim().length < 6) {
      setState({ kind: 'result', ok: false, message: 'Escribe el código completo de tu tarjeta.' });
      return;
    }
    setState({ kind: 'loading' });
    try {
      const apiHost = process.env.NEXT_PUBLIC_API_HOST || apiOrigin();
      const res = await fetch(`${apiHost}/wp-json/nakama/v1/gift-card-balance`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ code: code.trim() }),
      });
      const data = (await res.json()) as { status?: string; message?: string };
      setState({
        kind: 'result',
        ok: res.ok && data.status === 'active',
        message: data.message || 'No pudimos consultar el saldo. Intenta de nuevo.',
      });
    } catch {
      setState({ kind: 'result', ok: false, message: 'No pudimos consultar el saldo. Revisa tu conexión e intenta de nuevo.' });
    }
  };

  return (
    <form onSubmit={check} className="nk-detail-promos nk-manga-border" aria-labelledby="nk-gc-balance-title">
      <div className="nk-detail-promos-head" id="nk-gc-balance-title">
        <span className="material-icons-outlined">account_balance_wallet</span>
        Consulta tu saldo
      </div>
      <label htmlFor="nk-gc-balance-code" style={{ display: 'block', fontSize: '0.85rem', margin: '8px 0 6px' }}>
        ¿Ya tienes una tarjeta? Escribe su código para ver cuánto saldo le queda.
      </label>
      <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
        <input
          id="nk-gc-balance-code"
          type="text"
          inputMode="text"
          autoComplete="off"
          autoCapitalize="characters"
          spellCheck={false}
          placeholder="NK-XXXX-XXXX-XXXX"
          value={code}
          onChange={event => setCode(event.target.value)}
          className="nk-manga-border"
          style={{ flex: '1 1 180px', padding: '8px 10px', background: 'var(--nk-bg-body)', color: 'var(--nk-text-main)', border: '2px solid var(--nk-border)', fontFamily: 'monospace', textTransform: 'uppercase' }}
        />
        <button type="submit" className="nk-btn nk-manga-border" disabled={state.kind === 'loading'} style={{ padding: '8px 16px', fontWeight: 800 }}>
          {state.kind === 'loading' ? 'CONSULTANDO…' : 'CONSULTAR'}
        </button>
      </div>
      <p role="status" aria-live="polite" style={{ margin: state.kind === 'result' ? '10px 0 0' : 0, fontSize: '0.85rem', fontWeight: 700, color: state.kind === 'result' && state.ok ? 'var(--nk-success, #198754)' : 'var(--nk-text-sec)' }}>
        {state.kind === 'result' ? state.message : ''}
      </p>
    </form>
  );
}
