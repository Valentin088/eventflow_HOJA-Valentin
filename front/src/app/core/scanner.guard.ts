import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { AuthService } from './auth.service';

/** Réserve la page de contrôle QR aux bénévoles (ROLE_SCANNER) et administrateurs. */
export const scannerGuard: CanActivateFn = (_route, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);

  if (!auth.isAuthenticated()) {
    return router.createUrlTree(['/login'], { queryParams: { returnUrl: state.url } });
  }
  if (!auth.isScanner()) {
    return router.createUrlTree(['/events']);
  }
  return true;
};
