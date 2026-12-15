/**
 * Consentimiento de cookies (rastreadores GA4 + Meta Pixel).
 *
 * La decisión vive en localStorage['nakama_cookie_consent'] y el cambio se
 * anuncia con un CustomEvent: el banner (dentro de los providers) y
 * <Analytics/> (montado fuera, en layout.tsx) no comparten contexto de React,
 * así que el evento es lo que permite que los scripts arranquen al instante
 * cuando el cliente acepta, sin recargar la página.
 */

export type CookieConsent = 'accepted' | 'rejected';

export const CONSENT_EVENT = 'nakama:cookie-consent';

const STORAGE_KEY = 'nakama_cookie_consent';
const META_MATCH_KEY = 'nakama_meta_match_consent';
// v2: el consentimiento cubre también las solicitudes del cotizador (Lead).
const META_MATCH_VERSION = 'v2';

function hasMetaMatchConsent(): boolean {
  try {
    return localStorage.getItem(META_MATCH_KEY) === META_MATCH_VERSION;
  } catch {
    return false;
  }
}

/** El checkout de WooCommerce lee esta cookie del mismo dominio. */
export function syncCheckoutConsent(value: CookieConsent | null): void {
  if (typeof document === 'undefined') return;
  const accepted = value === 'accepted';
  const shareMatchData = accepted && hasMetaMatchConsent();
  try {
    document.cookie = `nakama_marketing_consent=${accepted ? 'accepted' : ''}; Max-Age=${accepted ? 31536000 : 0}; Path=/; SameSite=Lax; Secure`;
    document.cookie = `${META_MATCH_KEY}=${shareMatchData ? META_MATCH_VERSION : ''}; Max-Age=${shareMatchData ? 31536000 : 0}; Path=/; SameSite=Lax; Secure`;
  } catch {
    // Checkout will leave Meta disabled if the browser blocks the cookie.
  }
}

/** Decisión guardada, o null si el cliente todavía no decide. SSR-safe. */
export function getCookieConsent(): CookieConsent | null {
  if (typeof window === 'undefined') return null;
  try {
    const value = localStorage.getItem(STORAGE_KEY);
    return value === 'accepted' || value === 'rejected' ? value : null;
  } catch {
    return null;
  }
}

export function shouldShowCookieBanner(): boolean {
  const consent = getCookieConsent();
  return consent === null || (consent === 'accepted' && !hasMetaMatchConsent());
}

export function setCookieConsent(value: CookieConsent): void {
  if (typeof window === 'undefined') return;
  try {
    localStorage.setItem(STORAGE_KEY, value);
    if (value === 'accepted') {
      localStorage.setItem(META_MATCH_KEY, META_MATCH_VERSION);
    } else {
      localStorage.removeItem(META_MATCH_KEY);
    }
  } catch {
    /* Storage bloqueado (modo privado estricto): el banner reaparecerá. */
  }
  syncCheckoutConsent(value);
  window.dispatchEvent(new CustomEvent<CookieConsent>(CONSENT_EVENT, { detail: value }));
}
