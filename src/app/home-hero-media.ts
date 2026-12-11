import type { HomeHeroMedia } from './components/home/ScrollytellingHero';

/** Respuesta del endpoint hero-config (plugin Nakama Hero) o de site-config.json. */
export interface HomeHeroResponse {
  home?: {
    mode?: string;
    webm?: string;
    mp4?: string;
    url?: string;
    slides?: { image?: string; mobile_image?: string }[];
  };
  all_pages?: { video?: string; image?: string };
}

/**
 * Convierte la configuración del hero en lo que pinta la portada. Sin
 * 'use client': la usan el build (page.tsx) y el navegador (HomeClientPage).
 */
export function readHeroMedia(data: HomeHeroResponse | null): HomeHeroMedia {
  const home = data?.home;
  if (home?.mode === 'carousel' && Array.isArray(home.slides)) {
    const slides = home.slides.flatMap(slide => {
      if (!slide || typeof slide.image !== 'string' || !slide.image) return [];
      const mobileImage = typeof slide.mobile_image === 'string' ? slide.mobile_image : undefined;
      return [{ image: slide.image, mobileImage }];
    });
    if (slides.length) return { mode: 'carousel', slides };
  }
  return {
    mode: 'video',
    webm: home?.webm,
    mp4: home?.mp4,
    url: home?.url,
    video: data?.all_pages?.video,
    image: data?.all_pages?.image,
  };
}
