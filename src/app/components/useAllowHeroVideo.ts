'use client';

import { useSyncExternalStore } from 'react';

/** Ancho mínimo (px) a partir del cual se reproduce el video de fondo del hero. */
export const HERO_VIDEO_MIN_WIDTH = 768;

type NavigatorWithConnection = Navigator & { connection?: { saveData?: boolean } };

/**
 * Decide si conviene descargar el video de fondo de un hero.
 *
 * Los videos del hero pesan varios MB: en móvil (datos), con "Ahorro de datos"
 * o con "Reducir movimiento" se muestra solo la imagen/fondo. En el HTML
 * estático y durante la hidratación vale `null`, para no empezar la descarga
 * antes de decidir.
 */
export function shouldAllowHeroVideo(win: Window): boolean {
  const nav = win.navigator as NavigatorWithConnection;
  if (nav.connection?.saveData) return false;
  if (win.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return false;
  return win.innerWidth >= HERO_VIDEO_MIN_WIDTH;
}

function subscribe(onChange: () => void) {
  window.addEventListener('resize', onChange);
  return () => window.removeEventListener('resize', onChange);
}

export function useAllowHeroVideo(): boolean | null {
  return useSyncExternalStore<boolean | null>(subscribe, () => shouldAllowHeroVideo(window), () => null);
}
