'use client';

import React from 'react';
import { useLanguage } from './context/LanguageContext';
import ScrollytellingHero, { type HomeHeroMedia } from './components/home/ScrollytellingHero';
import { 
  LazyCategorySection, 
  CategoriesExplore, 
  ScrollContainer 
} from './components/home/HomeClientComponents';
import { Product } from '@/types/product';
import { fetchProductsSearch } from './data/products';
import { apiOrigin } from '@/lib/api-host';

interface HomeHeroResponse {
  home?: {
    mode?: string;
    webm?: string;
    mp4?: string;
    url?: string;
    slides?: { image?: string; mobile_image?: string }[];
  };
  all_pages?: { video?: string; image?: string };
}

function readHeroMedia(data: HomeHeroResponse | null): HomeHeroMedia {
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

export default function HomeClientPage({ bestSellers: initialBestSellers, heroSources: initialHeroSources }: { bestSellers: Product[]; heroSources?: HomeHeroMedia }) {
  const { t } = useLanguage();
  const [bestSellers, setBestSellers] = React.useState<Product[]>(initialBestSellers || []);
  const [heroSources, setHeroSources] = React.useState<HomeHeroMedia | undefined>(initialHeroSources);

  React.useEffect(() => {
    // Cargar Best Sellers si vinieron vacíos (en dev o primera carga estática):
    // los 20 productos con más ventas reales (contador total_sales), no una categoría.
    if (!initialBestSellers?.length) {
      fetchProductsSearch({ orderby: 'sales', limit: 20 })
        .then(data => {
          if (data && data.products) {
            // Refuerzo client-side por si el plugin desplegado aún no soporta orderby.
            const sorted = [...data.products].sort((a, b) => (b.salesCount || 0) - (a.salesCount || 0));
            setBestSellers(sorted.slice(0, 20));
          }
        })
        .catch(err => console.error("Error fetching best sellers:", err));
    }

  }, [initialBestSellers]);

  React.useEffect(() => {
    if (initialHeroSources) return;
    const controller = new AbortController();
    let mounted = true;
    const timeout = window.setTimeout(() => controller.abort(), 5000);

    // nkcb evita que LiteSpeed sirva el modo anterior después de guardar en WordPress.
    fetch((process.env.NEXT_PUBLIC_WP_REST_URL || apiOrigin()) + `/?rest_route=/nakama/v1/hero-config&nkcb=${Date.now()}`, {
      signal: controller.signal,
    })
      .then(response => response.ok ? response.json() : null)
      .then(data => {
        if (mounted) setHeroSources(readHeroMedia(data));
      })
      .catch(() => {
        if (mounted) setHeroSources({ mode: 'video' });
      })
      .finally(() => window.clearTimeout(timeout));

    return () => {
      mounted = false;
      window.clearTimeout(timeout);
      controller.abort();
    };
  }, [initialHeroSources]);

  return (
    <div className="nk-home-page">
      {/* 1. Scrollytelling Hero (Client Component) */}
      <ScrollytellingHero heroSources={heroSources} />

      {/* 2. Promotional Marquee Bar */}
      <div className="nk-marquee-bar nk-manga-border" style={{ borderLeft: 'none', borderRight: 'none' }}>
        <div className="nk-marquee-wrapper">
          <div className="nk-marquee-content animate-marquee">
            <span>• {t('marquee.welcome')} •</span>
            <span>• {t('marquee.shipping')} •</span>
            <span>• {t('marquee.msi')} •</span>
            <span>• {t('marquee.transfer')} •</span>
            <span>• {t('marquee.welcome')} •</span>
            <span>• {t('marquee.shipping')} •</span>
            <span>• {t('marquee.msi')} •</span>
            <span>• {t('marquee.transfer')} •</span>
          </div>
        </div>
      </div>

      {/* 3. Welcome / Intro Section */}
      <section className="nk-home-section" style={{ background: 'var(--nk-bg-wrapper)', position: 'relative', overflow: 'hidden' }}>
        <div className="op-floating-text" style={{ top: '10%', left: '-5%', fontSize: '15rem', transform: 'rotate(-15deg)', pointerEvents: 'none' }}>海賊</div>
        <div className="op-floating-text" style={{ bottom: '5%', right: '-5%', fontSize: '12rem', transform: 'rotate(10deg)', pointerEvents: 'none' }}>仲間</div>
        
        <div className="nk-container" style={{ position: 'relative', zIndex: 1 }}>
          <div style={{ textAlign: 'center', maxWidth: '800px', margin: '0 auto' }}>
            <span className="nk-store-hero-badge">{t('home.intro.badge')}</span>
            <h1 className="nk-section-title" style={{ marginBottom: '20px' }}>{t('home.intro.title')}</h1>
            <p style={{ fontSize: '1.2rem', color: 'var(--nk-text-sec)', lineHeight: '1.6', marginBottom: '30px' }}>
              {t('home.intro.text')}
            </p>
          </div>
        </div>
      </section>

      {/* 4. Best Sellers */}
      <section className="nk-home-section">
        <div className="nk-container" style={{ maxWidth: '100%', padding: 0 }}>
          <div className="nk-home-section-header" style={{ padding: '0 20px', marginBottom: '30px' }}>
            <div>
              <h2 className="nk-section-title">{t('home.bestsellers.title')}</h2>
              <p className="pulse-red-text" style={{ letterSpacing: '2px', fontWeight: '800' }}>{t('home.bestsellers.reward')}</p>
            </div>
          </div>
          <ScrollContainer products={bestSellers} />
        </div>
      </section>

      {/* 5. Dynamic Product Sections (Lazy Loaded Client Components) */}
      <LazyCategorySection title={t('nav.embroidery')} categorySlug="bordados" href="/store?category=bordados" />
      <LazyCategorySection title={t('nav.combo')} categorySlug="bordado-con-estampado" href="/store?category=bordado-con-estampado" />
      <LazyCategorySection title={t('nav.prints')} categorySlug="estampados" href="/store?category=estampados" />
      <LazyCategorySection title={t('nav.caps')} categorySlug="gorras" href="/store?category=gorras" />
      <LazyCategorySection title={t('nav.plain')} categorySlug="lisas" href="/store?category=lisas" />
      <LazyCategorySection title={t('nav.variety')} categorySlug="variedad" href="/store?category=variedad" />

      {/* 6. Explore By Category Slider */}
      <CategoriesExplore />
    </div>
  );
}
