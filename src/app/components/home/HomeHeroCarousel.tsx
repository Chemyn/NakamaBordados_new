'use client';

import { useEffect, useRef, useState, useSyncExternalStore, type ReactNode, type TouchEvent } from 'react';
import { useLanguage } from '../../context/LanguageContext';
import styles from './ScrollytellingHero.module.css';

export interface HeroSlide {
  image: string;
  mobileImage?: string;
}

const REDUCED_MOTION = '(prefers-reduced-motion: reduce)';

function subscribeToMotionPreference(onChange: () => void) {
  const query = window.matchMedia(REDUCED_MOTION);
  query.addEventListener('change', onChange);
  return () => query.removeEventListener('change', onChange);
}

function CarouselPicture({ slide }: { slide: HeroSlide }) {
  const [mobileUnavailable, setMobileUnavailable] = useState(false);

  return (
    <picture className={styles.picture}>
      {slide.mobileImage && !mobileUnavailable && (
        <source media="(max-width: 767px)" srcSet={slide.mobileImage} />
      )}
      <img
        src={slide.image}
        alt=""
        fetchPriority="high"
        onError={event => {
          if (slide.mobileImage && event.currentTarget.currentSrc !== event.currentTarget.src) {
            setMobileUnavailable(true);
          }
        }}
      />
    </picture>
  );
}

export default function HomeHeroCarousel({ slides, children }: { slides: readonly HeroSlide[]; children: ReactNode }) {
  const { t } = useLanguage();
  const [active, setActive] = useState(0);
  const [playing, setPlaying] = useState(true);
  const touchStart = useRef<{ x: number; y: number } | null>(null);
  const reducedMotion = useSyncExternalStore(
    subscribeToMotionPreference,
    () => window.matchMedia(REDUCED_MOTION).matches,
    () => true,
  );
  const multiple = slides.length > 1;

  useEffect(() => {
    if (!multiple || !playing || reducedMotion) return;
    const timer = window.setTimeout(() => setActive((active + 1) % slides.length), 5000);
    return () => window.clearTimeout(timer);
  }, [active, multiple, playing, reducedMotion, slides.length]);

  function showSlide(index: number) {
    setActive((index + slides.length) % slides.length);
    setPlaying(false);
  }

  function startSwipe(event: TouchEvent<HTMLElement>) {
    const touch = event.touches[0];
    touchStart.current = event.touches.length === 1 ? { x: touch.clientX, y: touch.clientY } : null;
  }

  function finishSwipe(event: TouchEvent<HTMLElement>) {
    const start = touchStart.current;
    touchStart.current = null;
    const touch = event.changedTouches[0];
    if (!start || !touch || event.touches.length) return;
    const dx = touch.clientX - start.x;
    const dy = touch.clientY - start.y;
    if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy)) {
      showSlide(active + (dx < 0 ? 1 : -1));
    }
  }

  return (
    <section
      className={`nk-video-hero ${styles.hero}${multiple ? ` ${styles.carousel}` : ''}`}
      onTouchStart={multiple ? startSwipe : undefined}
      onTouchEnd={multiple ? finishSwipe : undefined}
      onTouchCancel={() => { touchStart.current = null; }}
      onFocus={event => {
        if (event.target.matches(':focus-visible')) setPlaying(false);
      }}
    >
      <CarouselPicture key={active} slide={slides[active]} />
      {children}
      {multiple && (
        <div className={styles.controls} role="group" aria-label={t('hero.carousel.controls')}>
          {!reducedMotion && (
            <button type="button" aria-label={t(playing ? 'hero.carousel.pause' : 'hero.carousel.play')} onClick={() => setPlaying(!playing)}>
              <span className="material-icons-outlined" aria-hidden="true">{playing ? 'pause' : 'play_arrow'}</span>
            </button>
          )}
          <button type="button" aria-label={t('hero.carousel.previous')} onClick={() => showSlide(active - 1)}>
            <span className="material-icons-outlined" aria-hidden="true">chevron_left</span>
          </button>
          <div className={styles.dots}>
            {slides.map((_, index) => (
              <button
                key={index}
                type="button"
                className={styles.dot}
                aria-label={`${t('hero.carousel.slide')} ${index + 1}`}
                aria-current={active === index ? 'true' : undefined}
                onClick={() => showSlide(index)}
              />
            ))}
          </div>
          <button type="button" aria-label={t('hero.carousel.next')} onClick={() => showSlide(active + 1)}>
            <span className="material-icons-outlined" aria-hidden="true">chevron_right</span>
          </button>
        </div>
      )}
    </section>
  );
}
