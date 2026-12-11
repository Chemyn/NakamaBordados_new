'use client';

import React from 'react';
import { useLanguage } from '../../context/LanguageContext';
import Link from 'next/link';
import HomeHeroCarousel, { type HeroSlide } from './HomeHeroCarousel';
import styles from './ScrollytellingHero.module.css';
import { useAfterPageLoad, useAllowHeroVideo } from '../useAllowHeroVideo';

interface HeroVideoSources {
  mode: 'video';
  webm?: string;
  mp4?: string;
  url?: string;
  video?: string;
  image?: string;
}

export type HomeHeroMedia = HeroVideoSources | { mode: 'carousel'; slides: HeroSlide[] };

const DEFAULT_WEBM = 'https://nakamabordados.com/wp-content/uploads/2026/01/banner2.webm';
const DEFAULT_MP4 = 'https://nakamabordados.com/wp-content/uploads/2026/01/banner2.mp4';

function VideoBackground({ media }: { media: HeroVideoSources }) {
  const allowVideo = useAllowHeroVideo();
  const pageLoaded = useAfterPageLoad();
  const sources: { src: string; type?: string }[] = [];
  if (media.webm || media.mp4 || media.url) {
    if (media.webm) sources.push({ src: media.webm, type: 'video/webm' });
    if (media.mp4) sources.push({ src: media.mp4, type: 'video/mp4' });
    else if (media.url) sources.push({ src: media.url });
  } else if (media.video) {
    sources.push({ src: media.video });
  } else if (media.image) {
    return <div aria-hidden="true" className={styles.image} style={{ backgroundImage: `url(${media.image})` }} />;
  } else {
    sources.push({ src: DEFAULT_WEBM, type: 'video/webm' });
    sources.push({ src: DEFAULT_MP4, type: 'video/mp4' });
  }

  // Móvil, ahorro de datos o movimiento reducido: sin video (pesa varios MB).
  // Se muestra la imagen configurada en el hero manager, si existe.
  if (allowVideo !== true) {
    return allowVideo === false && media.image
      ? <div aria-hidden="true" className={styles.image} style={{ backgroundImage: `url(${media.image})` }} />
      : null;
  }

  // El video se monta cuando la página ya cargó; antes, solo el póster.
  if (!pageLoaded) {
    return media.image
      ? <div aria-hidden="true" className={styles.image} style={{ backgroundImage: `url(${media.image})` }} />
      : null;
  }

  return (
    <video key={sources.map(source => source.src).join('|')} autoPlay muted loop playsInline preload="metadata" poster={media.image || undefined} aria-hidden="true" className={`nk-hero-video ${styles.video}`}>
      {sources.map((source, index) => <source key={index} src={source.src} type={source.type} />)}
    </video>
  );
}

export default function ScrollytellingHero({ heroSources }: { heroSources?: HomeHeroMedia }) {
  const { t } = useLanguage();

  const overlay = (
    <>
      <div className={styles.gradient} aria-hidden="true" />
      <div className={`nk-container ${styles.content}`}>
        <div style={{ textAlign: 'center', maxWidth: '800px' }}>
          <span className="nk-store-hero-badge" style={{ background: 'var(--nk-primary)', color: 'white', border: 'none', marginBottom: '20px' }}>
            {t('hero.scrolly.badge')}
          </span>
          {/* El tamaño lo gobierna .nk-section-title (clamp global con
              !important); un fontSize inline aquí es código muerto. */}
          {/* Lema visual: no es el <h1> de la página (ese es el título
              descriptivo de la intro), para tener un solo <h1> por página. */}
          <p className="nk-section-title font-display" style={{ color: 'white', textShadow: '4px 4px 0px #000', lineHeight: 0.9, marginBottom: '30px' }}>
            {t('hero.scrolly.title')}
          </p>
          <div style={{ display: 'flex', gap: '20px', justifyContent: 'center', flexWrap: 'wrap' }}>
            <Link href="/store" className="nk-btn nk-btn-hero nk-manga-border" style={{ boxShadow: 'var(--nk-manga-shadow-lg)' }}>
               EXPLORAR TIENDA
            </Link>
            {/* nk-btn-darkfill: fondo negro fijo; en dark el texto sigue blanco
                (exento del override ámbar→texto oscuro de globals.css) */}
            <Link href="/cotizador" className="nk-btn nk-btn-hero nk-btn-darkfill nk-manga-border" style={{ background: '#000000', color: '#ffffff', boxShadow: 'var(--nk-manga-shadow-lg)' }}>
               PERSONALIZADOS / COTIZAR
            </Link>
          </div>
          {/* Fila propia para que siempre quede DEBAJO de Personalizados */}
          <div style={{ display: 'flex', justifyContent: 'center', marginTop: '20px' }}>
            <Link href="/promociones" className="nk-btn nk-btn-hero nk-manga-border" style={{ background: '#ffffff', color: 'var(--nk-primary)', boxShadow: 'var(--nk-manga-shadow-lg)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: '8px' }}>
               <span className="material-icons-outlined" style={{ fontSize: '20px' }}>local_activity</span>
               {t('hero.promos_btn')}
            </Link>
          </div>
        </div>
      </div>

      <div className={styles.scrollIndicator} aria-hidden="true">
        <span className="material-icons-outlined" style={{ color: '#fff', fontSize: '32px' }}>keyboard_double_arrow_down</span>
      </div>
    </>
  );

  if (heroSources?.mode === 'carousel' && heroSources.slides.length) {
    return <HomeHeroCarousel slides={heroSources.slides}>{overlay}</HomeHeroCarousel>;
  }

  return (
    <section className={`nk-video-hero ${styles.hero}`}>
      {heroSources && <VideoBackground media={heroSources.mode === 'video' ? heroSources : { mode: 'video' }} />}
      {overlay}
    </section>
  );
}
