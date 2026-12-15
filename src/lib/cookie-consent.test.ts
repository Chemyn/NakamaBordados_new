// @vitest-environment-options {"url":"https://nakamabordados.com/"}
import { beforeEach, describe, expect, it } from 'vitest';
import { getCookieConsent, setCookieConsent, shouldShowCookieBanner, syncCheckoutConsent } from './cookie-consent';

describe('consent for Meta purchase matching', () => {
  beforeEach(() => {
    localStorage.clear();
    syncCheckoutConsent(null);
  });

  it('asks again after the old notice without enabling billing match data', () => {
    localStorage.setItem('nakama_cookie_consent', 'accepted');
    syncCheckoutConsent(getCookieConsent());

    expect(shouldShowCookieBanner()).toBe(true);
    expect(document.cookie).toContain('nakama_marketing_consent=accepted');
    expect(document.cookie).not.toContain('nakama_meta_match_consent=');
  });

  it('asks again after the v1 notice, which did not cover quote requests', () => {
    localStorage.setItem('nakama_cookie_consent', 'accepted');
    localStorage.setItem('nakama_meta_match_consent', 'v1');
    syncCheckoutConsent(getCookieConsent());

    expect(shouldShowCookieBanner()).toBe(true);
    expect(document.cookie).not.toContain('nakama_meta_match_consent=');
  });

  it('enables billing matching after acceptance and removes it after rejection', () => {
    setCookieConsent('accepted');
    expect(shouldShowCookieBanner()).toBe(false);
    expect(document.cookie).toContain('nakama_meta_match_consent=v2');

    setCookieConsent('rejected');
    expect(shouldShowCookieBanner()).toBe(false);
    expect(document.cookie).not.toContain('nakama_meta_match_consent=');
    expect(document.cookie).not.toContain('nakama_marketing_consent=');
  });
});
