'use client';

import { useEffect, useState, useSyncExternalStore } from 'react';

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

/**
 * true cuando la página ya terminó de cargar (evento `load`) y el navegador
 * quedó libre: el video del hero (varios MB) no compite con el HTML, el JS
 * ni la imagen principal. Mientras tanto se muestra el póster.
 */
export function useAfterPageLoad(): boolean {
  const [ready, setReady] = useState(false);

  useEffect(() => {
    let idleHandle: number | null = null;
    let timeoutHandle: number | null = null;
    const markReady = () => {
      const win = window as Window & { requestIdleCallback?: (cb: () => void, opts?: { timeout: number }) => number };
      if (typeof win.requestIdleCallback === 'function') {
        idleHandle = win.requestIdleCallback(() => setReady(true), { timeout: 2000 });
      } else {
        setReady(true);
      }
    };

    if (document.readyState === 'complete') {
      markReady();
    } else {
      const onLoad = () => markReady();
      window.addEventListener('load', onLoad, { once: true });
      // Respaldo por si `load` tarda (una imagen lenta): no se retrasa más de 6 s.
      timeoutHandle = window.setTimeout(() => setReady(true), 6000);
      return () => {
        window.removeEventListener('load', onLoad);
        if (timeoutHandle !== null) window.clearTimeout(timeoutHandle);
        const win = window as Window & { cancelIdleCallback?: (handle: number) => void };
        if (idleHandle !== null) win.cancelIdleCallback?.(idleHandle);
      };
    }

    return () => {
      const win = window as Window & { cancelIdleCallback?: (handle: number) => void };
      if (idleHandle !== null) win.cancelIdleCallback?.(idleHandle);
    };
  }, []);

  return ready;
}
