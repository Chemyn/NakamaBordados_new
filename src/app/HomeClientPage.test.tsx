import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import HomeClientPage from './HomeClientPage';
import { LanguageProvider } from './context/LanguageContext';
import ScrollytellingHero from './components/home/ScrollytellingHero';
import { resetSnapshotCacheForTests } from '@/lib/static-snapshot';

vi.mock('./components/home/HomeClientComponents', () => ({
  LazyCategorySection: () => null,
  CategoriesExplore: () => null,
  ScrollContainer: () => null,
}));

vi.mock('./data/products', () => ({
  fetchProductsSearch: vi.fn().mockResolvedValue({ products: [] }),
}));

const desktop = 'https://example.com/desktop.jpg';
const mobile = 'https://example.com/mobile.jpg';
const next = 'https://example.com/next.jpg';
const slides = [{ image: desktop, mobileImage: mobile }, { image: next }];

function setReducedMotion(matches: boolean) {
  vi.stubGlobal('matchMedia', vi.fn(() => ({
    matches,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
  })));
}

function renderCarousel(items = slides) {
  return render(
    <LanguageProvider>
      <ScrollytellingHero heroSources={{ mode: 'carousel', slides: items }} />
    </LanguageProvider>,
  );
}

describe('Nakama Hero', () => {
  beforeEach(() => {
    setReducedMotion(false);
    resetSnapshotCacheForTests();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('espera al modo de WordPress y carga el carrusel sin montar el video', async () => {
    let respond!: (response: Response) => void;
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(resolve => { respond = resolve; })));
    const { container } = render(<LanguageProvider><HomeClientPage bestSellers={[]} /></LanguageProvider>);

    expect(screen.getByText('Domina el Grand Line')).toBeVisible();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(container.querySelector('video, picture')).toBeNull();

    await act(async () => {
      respond(Response.json({
        hero: {
          home: {
            mode: 'carousel',
            mp4: 'https://example.com/retained.mp4',
            slides: [{ image: desktop, mobile_image: mobile }, { image: next }],
          },
        },
      }));
    });

    expect(screen.getByRole('group', { name: 'Controles del carrusel' })).toBeVisible();
    expect(container.querySelector('video')).toBeNull();
    expect(container.querySelector('picture source')).toHaveAttribute('srcset', mobile);
    expect(container.querySelector('picture source')).toHaveAttribute('media', '(max-width: 767px)');
    expect(container.querySelector('picture img')).toHaveAttribute('src', desktop);
    expect(screen.getByRole('link', { name: 'EXPLORAR TIENDA' })).toBeVisible();
  });

  it('mantiene el video con una configuración anterior y recupera el predeterminado si falla WordPress', async () => {
    const legacy = 'https://example.com/legacy.mp4';
    // Sin snapshot publicado: el hero sale del REST de WordPress.
    const restResponses = [Response.json({ home: { mp4: legacy } }), Response.json(null, { status: 503 })];
    vi.stubGlobal('fetch', vi.fn((url: string) => Promise.resolve(
      url.includes('/nakama-cache/') ? new Response('', { status: 404 }) : restResponses.shift()!,
    )));

    const first = await act(async () => render(<LanguageProvider><HomeClientPage bestSellers={[]} /></LanguageProvider>));
    expect(first.container.querySelector('video source')).toHaveAttribute('src', legacy);
    first.unmount();
    resetSnapshotCacheForTests();

    const second = await act(async () => render(<LanguageProvider><HomeClientPage bestSellers={[]} /></LanguageProvider>));
    expect(second.container.querySelector('video source')).toHaveAttribute('src', expect.stringContaining('banner2.webm'));
  });

  it('avanza cada cinco segundos, permite pausar y admite flechas, puntos y gestos', () => {
    vi.useFakeTimers();
    const { container } = renderCarousel();
    const image = () => container.querySelector('picture img');

    act(() => vi.advanceTimersByTime(5000));
    expect(image()).toHaveAttribute('src', next);
    expect(container.querySelector('picture source')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Pausar carrusel' }));
    act(() => vi.advanceTimersByTime(10000));
    expect(image()).toHaveAttribute('src', next);

    fireEvent.click(screen.getByRole('button', { name: 'Imagen siguiente' }));
    expect(image()).toHaveAttribute('src', desktop);
    fireEvent.click(screen.getByRole('button', { name: 'Mostrar imagen 2' }));
    expect(image()).toHaveAttribute('src', next);
    expect(screen.getByRole('button', { name: 'Mostrar imagen 2' })).toHaveAttribute('aria-current', 'true');

    const hero = container.querySelector('section')!;
    fireEvent.touchStart(hero, { touches: [{ clientX: 160, clientY: 150 }] });
    fireEvent.touchEnd(hero, { touches: [], changedTouches: [{ clientX: 60, clientY: 156 }] });
    expect(image()).toHaveAttribute('src', desktop);
    fireEvent.touchStart(hero, { touches: [{ clientX: 160, clientY: 150 }] });
    fireEvent.touchEnd(hero, { touches: [], changedTouches: [{ clientX: 145, clientY: 240 }] });
    expect(image()).toHaveAttribute('src', desktop);

    fireEvent.click(screen.getByRole('button', { name: 'Reanudar carrusel' }));
    act(() => vi.advanceTimersByTime(5000));
    expect(image()).toHaveAttribute('src', next);
  });

  it('muestra una sola imagen fija y respeta la preferencia de movimiento reducido', () => {
    vi.useFakeTimers();
    setReducedMotion(true);
    const single = renderCarousel([slides[0]]);
    expect(screen.queryByRole('group', { name: 'Controles del carrusel' })).toBeNull();
    expect(single.container.querySelector('picture img')).toHaveAttribute('src', desktop);
    single.unmount();

    const { container } = renderCarousel();
    act(() => vi.advanceTimersByTime(6000));
    expect(container.querySelector('picture img')).toHaveAttribute('src', desktop);
    expect(screen.queryByRole('button', { name: 'Pausar carrusel' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Imagen anterior' }));
    expect(container.querySelector('picture img')).toHaveAttribute('src', next);
  });
});
