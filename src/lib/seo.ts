import type { Metadata } from 'next';

export const SITE_URL = 'https://nakamabordados.com';
export const SITE_NAME = 'Nakama Bordados';
export const DEFAULT_OG_IMAGE = '/og-banner.png';

/** Metadata completa (título, descripción, canónica, OG y Twitter) de una página pública. */
export function pageMetadata({ title, description, path, image = DEFAULT_OG_IMAGE }: {
  title: string;
  description: string;
  path: string;
  image?: string;
}): Metadata {
  return {
    title,
    description,
    alternates: { canonical: path },
    openGraph: { title, description, url: path, siteName: SITE_NAME, locale: 'es_MX', type: 'website', images: [image] },
    twitter: { card: 'summary_large_image', title, description, images: [image] },
  };
}
