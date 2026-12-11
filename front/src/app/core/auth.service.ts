import { HttpClient } from '@angular/common/http';
import { computed, inject, Injectable, signal } from '@angular/core';
import { Observable, tap } from 'rxjs';

const TOKEN_KEY = 'eventflow.token';

interface JwtPayload {
  username: string;
  roles: string[];
  exp: number;
}

/**
 * Gère le JWT : connexion via POST /api/login, stockage, décodage du contenu (email, rôles, expiration).
 * Le token est stocké dans localStorage : simple, mais lisible par tout script de la page (XSS).
 * Alternative plus sûre à discuter : cookie HttpOnly posé par l'API.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly http = inject(HttpClient);
  private readonly tokenSignal = signal<string | null>(this.readValidToken());

  readonly token = this.tokenSignal.asReadonly();
  readonly payload = computed(() => decode(this.tokenSignal()));
  readonly isAuthenticated = computed(() => this.payload() !== null);
  readonly email = computed(() => this.payload()?.username ?? null);
  readonly isAdmin = computed(() => this.payload()?.roles.includes('ROLE_ADMIN') ?? false);
  /** Autorise l'accès à /scan pour ROLE_SCANNER et ROLE_ADMIN (miroir de la hiérarchie Symfony). */
  readonly isScanner = computed(() => {
    const roles = this.payload()?.roles ?? [];
    return roles.includes('ROLE_SCANNER') || roles.includes('ROLE_ADMIN');
  });

  login(email: string, password: string): Observable<{ token: string }> {
    return this.http
      .post<{ token: string }>('/api/login', { email, password })
      .pipe(tap(({ token }) => this.store(token)));
  }

  logout(): void {
    localStorage.removeItem(TOKEN_KEY);
    this.tokenSignal.set(null);
  }

  private store(token: string): void {
    localStorage.setItem(TOKEN_KEY, token);
    this.tokenSignal.set(token);
  }

  private readValidToken(): string | null {
    const token = localStorage.getItem(TOKEN_KEY);
    return decode(token) ? token : null;
  }
}

/** Décode la partie centrale du JWT (sans vérifier la signature : c'est le rôle de l'API). */
function decode(token: string | null): JwtPayload | null {
  if (!token) {
    return null;
  }
  try {
    const base64 = token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
    const payload = JSON.parse(atob(base64)) as JwtPayload;
    return payload.exp * 1000 > Date.now() ? payload : null;
  } catch {
    return null;
  }
}
