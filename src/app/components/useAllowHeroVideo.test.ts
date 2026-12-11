import { describe, expect, it } from 'vitest';
import { shouldAllowHeroVideo } from './useAllowHeroVideo';

function fakeWindow({ width = 1280, saveData = false, reducedMotion = false } = {}) {
  return {
    innerWidth: width,
    navigator: { connection: { saveData } },
    matchMedia: (query: string) => ({ matches: reducedMotion && query.includes('reduce') }),
  } as unknown as Window;
}

describe('shouldAllowHeroVideo', () => {
  it('reproduce el video en escritorio', () => {
    expect(shouldAllowHeroVideo(fakeWindow())).toBe(true);
  });

  it('no descarga el video en pantallas móviles', () => {
    expect(shouldAllowHeroVideo(fakeWindow({ width: 390 }))).toBe(false);
  });

  it('respeta el ahorro de datos', () => {
    expect(shouldAllowHeroVideo(fakeWindow({ saveData: true }))).toBe(false);
  });

  it('respeta la preferencia de movimiento reducido', () => {
    expect(shouldAllowHeroVideo(fakeWindow({ reducedMotion: true }))).toBe(false);
  });
});
