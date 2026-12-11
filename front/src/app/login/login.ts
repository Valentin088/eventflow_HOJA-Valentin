import { Component, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../core/auth.service';

@Component({
  selector: 'app-login',
  imports: [ReactiveFormsModule],
  template: `
    <section class="auth-layout">
      <div class="auth-hero">
        <span class="eyebrow">Billetterie associative</span>
        <h1>Gérez vos événements et inscriptions en toute simplicité.</h1>
        <p>
          Réservez votre place en un clic, suivez les jauges en temps réel et réglez vos billets
          payants via Stripe Checkout.
        </p>

        <ul class="feature-list">
          <li>
            <span class="feature-icon" aria-hidden="true">
              <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                width="16"
                height="16"
              >
                <path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7" />
              </svg>
            </span>
            Jauge garantie sous verrou transactionnel
          </li>
          <li>
            <span class="feature-icon" aria-hidden="true">
              <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                width="16"
                height="16"
              >
                <rect width="18" height="11" x="3" y="11" rx="2" />
                <path d="M7 11V7a5 5 0 0 1 10 0v4" />
              </svg>
            </span>
            Paiement sécurisé en mode test via Stripe
          </li>
          <li>
            <span class="feature-icon" aria-hidden="true">
              <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                width="16"
                height="16"
              >
                <circle cx="12" cy="12" r="9" />
                <path stroke-linecap="round" d="M12 7v5l3 2" />
              </svg>
            </span>
            Annulation et libération immédiate des places
          </li>
        </ul>
      </div>

      <div class="auth-card">
        <h2>Connexion</h2>
        <p class="auth-subtitle">Accédez aux événements à venir de votre association.</p>

        <form [formGroup]="form" (ngSubmit)="submit()" class="login-form">
          <div class="field">
            <label for="email">Adresse email</label>
            <input
              id="email"
              type="email"
              formControlName="email"
              autocomplete="username"
              placeholder="user@eventflow.test"
            />
          </div>

          <div class="field">
            <label for="password">Mot de passe</label>
            <div class="password-wrapper">
              <input
                id="password"
                [type]="showPassword() ? 'text' : 'password'"
                formControlName="password"
                autocomplete="current-password"
                placeholder="••••••••"
              />
              <button
                type="button"
                class="password-toggle"
                [attr.aria-label]="
                  showPassword() ? 'Masquer le mot de passe' : 'Afficher le mot de passe'
                "
                [attr.aria-pressed]="showPassword()"
                (click)="togglePasswordVisibility()"
              >
                @if (showPassword()) {
                  <svg
                    aria-hidden="true"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    width="18"
                    height="18"
                  >
                    <path
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a21.77 21.77 0 0 1 5.06-6.94M9.9 4.24A10.94 10.94 0 0 1 12 4c7 0 11 8 11 8a21.82 21.82 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"
                    />
                    <path stroke-linecap="round" stroke-linejoin="round" d="m1 1 22 22" />
                  </svg>
                } @else {
                  <svg
                    aria-hidden="true"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    width="18"
                    height="18"
                  >
                    <path
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12Z"
                    />
                    <circle cx="12" cy="12" r="3" />
                  </svg>
                }
              </button>
            </div>
          </div>

          @if (error()) {
            <p class="banner error" role="alert">{{ error() }}</p>
          }

          <button type="submit" class="btn-submit" [disabled]="form.invalid || loading()">
            {{ loading() ? 'Connexion en cours…' : 'Se connecter' }}
          </button>
        </form>

        <div class="demo-box">
          <p class="demo-title">Comptes de démonstration</p>
          <div class="demo-actions">
            <button
              type="button"
              class="demo-chip"
              (click)="fillDemo('user@eventflow.test', 'password')"
            >
              Membre (user&#64;eventflow.test)
            </button>
            <button
              type="button"
              class="demo-chip"
              (click)="fillDemo('scanner@eventflow.test', 'password')"
            >
              Contrôleur (scanner&#64;eventflow.test)
            </button>
            <button
              type="button"
              class="demo-chip"
              (click)="fillDemo('admin@eventflow.test', 'password')"
            >
              Admin (admin&#64;eventflow.test)
            </button>
          </div>
        </div>
      </div>
    </section>
  `,
})
/**
 * Page de connexion JWT avec bascule d'affichage du mot de passe et pré-remplissage des comptes démo.
 */
export class Login {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);

  protected readonly loading = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly showPassword = signal(false);
  protected readonly form = inject(FormBuilder).nonNullable.group({
    email: ['user@eventflow.test', [Validators.required, Validators.email]],
    password: ['', Validators.required],
  });

  togglePasswordVisibility(): void {
    this.showPassword.update((visible) => !visible);
  }

  fillDemo(email: string, password: string): void {
    this.form.setValue({ email, password });
    this.error.set(null);
  }

  /** Soumet les identifiants puis redirige vers l'URL demandée avant connexion (ou /events par défaut). */
  submit(): void {
    const { email, password } = this.form.getRawValue();
    this.loading.set(true);
    this.error.set(null);

    this.auth.login(email, password).subscribe({
      next: () => {
        const returnUrl = this.route.snapshot.queryParamMap.get('returnUrl') ?? '/events';
        this.router.navigateByUrl(returnUrl);
      },
      error: (err: { status?: number }) => {
        this.loading.set(false);
        this.error.set(err.status === 401 ? 'Identifiants invalides.' : 'API injoignable.');
      },
    });
  }
}
