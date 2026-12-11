import { DatePipe } from '@angular/common';
import { Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { EventItem, EventService, Registration } from './event.service';

type EventFilter = 'all' | 'registered' | 'free' | 'paid' | 'available' | 'full';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <div class="page-header">
      <div>
        <h1>Événements à venir</h1>
        <p class="page-subtitle">
          Réservez votre place en un clic — jauge en direct et paiement sécurisé Stripe.
        </p>
      </div>

      @if (events(); as list) {
        <div class="stats-strip" aria-label="Statistiques des événements">
          <div class="stat-card">
            <span class="stat-value">{{ list.length }}</span>
            <span class="stat-label">Événement(s)</span>
          </div>
          <div class="stat-card">
            <span class="stat-value">{{ registrationsByEvent().size }}</span>
            <span class="stat-label">Mes inscriptions</span>
          </div>
          <div class="stat-card">
            <span class="stat-value">{{ totalPlacesOpen() }}</span>
            <span class="stat-label">Places ouvertes</span>
          </div>
        </div>
      }
    </div>

    @if (paymentMessage()) {
      <div class="banner notice" [class.success]="paymentStatus() === 'success'" role="status">
        <span class="banner-content">{{ paymentMessage() }}</span>
        <button
          type="button"
          class="banner-dismiss"
          aria-label="Fermer le message"
          (click)="dismissPaymentMessage()"
        >
          ×
        </button>
      </div>
    }

    @if (actionError()) {
      <div class="banner error" role="alert">
        <span class="banner-content">{{ actionError() }}</span>
        <button
          type="button"
          class="banner-dismiss"
          aria-label="Fermer l'alerte"
          (click)="actionError.set(null)"
        >
          ×
        </button>
      </div>
    }

    @if (loadError()) {
      <div class="banner error" role="alert">
        <span class="banner-content">{{ loadError() }}</span>
      </div>
    } @else if (events() === null) {
      <div class="cards" aria-busy="true" aria-label="Chargement des événements">
        <div class="skeleton-card"></div>
        <div class="skeleton-card"></div>
        <div class="skeleton-card"></div>
      </div>
    } @else {
      <div class="toolbar">
        <div class="search-box">
          <svg
            aria-hidden="true"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            width="16"
            height="16"
          >
            <circle cx="11" cy="11" r="8" />
            <path stroke-linecap="round" d="m21 21-4.3-4.3" />
          </svg>
          <input
            type="search"
            aria-label="Rechercher un événement"
            placeholder="Rechercher un titre ou un lieu…"
            [value]="searchQuery()"
            (input)="onSearchInput($event)"
          />
        </div>

        <div class="filter-pills" role="group" aria-label="Filtrer les événements">
          <button
            type="button"
            class="filter-chip"
            [class.active]="activeFilter() === 'all'"
            (click)="activeFilter.set('all')"
          >
            Tous
          </button>
          <button
            type="button"
            class="filter-chip"
            [class.active]="activeFilter() === 'registered'"
            (click)="activeFilter.set('registered')"
          >
            Mes inscriptions
          </button>
          <button
            type="button"
            class="filter-chip"
            [class.active]="activeFilter() === 'free'"
            (click)="activeFilter.set('free')"
          >
            Gratuits
          </button>
          <button
            type="button"
            class="filter-chip"
            [class.active]="activeFilter() === 'paid'"
            (click)="activeFilter.set('paid')"
          >
            Payants
          </button>
          <button
            type="button"
            class="filter-chip"
            [class.active]="activeFilter() === 'available'"
            (click)="activeFilter.set('available')"
          >
            Places dispo
          </button>
          <button
            type="button"
            class="filter-chip"
            [class.active]="activeFilter() === 'full'"
            (click)="activeFilter.set('full')"
          >
            Complets
          </button>
        </div>
      </div>

      <ul class="cards">
        @for (event of filteredEvents(); track event.id) {
          <li class="card">
            <div class="card-top">
              <span class="date-pill">
                <svg
                  aria-hidden="true"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  width="13"
                  height="13"
                >
                  <rect width="18" height="18" x="3" y="4" rx="2" />
                  <path d="M16 2v4M8 2v4M3 10h18" />
                </svg>
                {{ event.startsAt | date: 'EEE d MMM · HH:mm' }}
              </span>
              <span class="price-pill" [class.free]="event.price <= 0">
                {{ formatPrice(event.price) }}
              </span>
            </div>

            <h2>{{ event.title }}</h2>

            @if (event.description) {
              <p class="card-desc">{{ event.description }}</p>
            }

            <div class="meta-row">
              <svg
                aria-hidden="true"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                width="15"
                height="15"
              >
                <path
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M12 21s-6-5.33-6-10a6 6 0 1 1 12 0c0 4.67-6 10-6 10Z"
                />
                <circle cx="12" cy="11" r="2" />
              </svg>
              <span>{{ event.location }}</span>
            </div>

            <div class="capacity-block">
              <div class="capacity-label">
                <span>{{ event.placesRestantes }} place(s) restante(s)</span>
                <span>Jauge : {{ event.capacity }}</span>
              </div>
              <div class="capacity-track" aria-hidden="true">
                <div
                  class="capacity-fill"
                  [class.low]="isLowCapacity(event)"
                  [class.empty]="event.placesRestantes <= 0"
                  [style.width.%]="occupancyPercent(event)"
                ></div>
              </div>
            </div>

            @let reg = registrationsByEvent().get(event.id);
            <div class="card-footer">
              @if (reg?.statut === 'confirmed') {
                <span class="badge inscribed">Inscrit</span>
                <div class="card-actions">
                  <button
                    type="button"
                    class="btn btn-ticket"
                    [disabled]="isDownloading(reg!.id) || isRegistering(event.id)"
                    (click)="onDownloadTicket(reg!.id)"
                  >
                    <svg
                      aria-hidden="true"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="2"
                      width="15"
                      height="15"
                    >
                      <path
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        d="M12 3v12m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"
                      />
                    </svg>
                    {{ isDownloading(reg!.id) ? 'Téléchargement…' : 'Billet PDF' }}
                  </button>
                  <button
                    type="button"
                    class="btn cancel"
                    [disabled]="isRegistering(event.id)"
                    (click)="onUnregister(event.id)"
                  >
                    Annuler
                  </button>
                </div>
              } @else if (reg?.statut === 'pending') {
                <span class="badge pending">Paiement en attente</span>
                <button
                  type="button"
                  class="btn cancel"
                  [disabled]="isRegistering(event.id)"
                  (click)="onUnregister(event.id)"
                >
                  Annuler l'attente
                </button>
              } @else if (event.placesRestantes <= 0) {
                <span class="badge full">Complet</span>
              } @else {
                <button
                  type="button"
                  class="btn register"
                  [disabled]="isRegistering(event.id)"
                  (click)="onRegister(event.id)"
                >
                  {{ event.price > 0 ? 'Payer et s’inscrire' : "S'inscrire" }}
                </button>
              }
            </div>
          </li>
        } @empty {
          <li class="empty-state">Aucun événement ne correspond à votre recherche.</li>
        }
      </ul>
    }
  `,
})
/**
 * Catalogue des événements : recherche, filtres, inscription (gratuite ou Stripe Checkout),
 * annulation et téléchargement du billet PDF.
 */
export class EventList {
  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly loadError = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  protected readonly paymentStatus = signal<'success' | 'cancelled' | null>(null);
  protected readonly paymentMessage = signal<string | null>(null);
  protected readonly searchQuery = signal('');
  protected readonly activeFilter = signal<EventFilter>('all');

  private readonly eventService = inject(EventService);
  private readonly route = inject(ActivatedRoute);

  protected readonly registrationsByEvent = signal<Map<number, Registration>>(new Map());
  private readonly pendingIds = signal<Set<number>>(new Set());
  private readonly downloadingIds = signal<Set<number>>(new Set());

  protected readonly totalPlacesOpen = computed(() => {
    const list = this.events() ?? [];
    return list.reduce((sum, e) => sum + Math.max(0, e.placesRestantes), 0);
  });

  protected readonly filteredEvents = computed(() => {
    const list = this.events() ?? [];
    const query = this.searchQuery().trim().toLowerCase();
    const filter = this.activeFilter();
    const regs = this.registrationsByEvent();

    return list.filter((event) => {
      if (query) {
        const matchesTitle = event.title.toLowerCase().includes(query);
        const matchesLocation = event.location.toLowerCase().includes(query);
        if (!matchesTitle && !matchesLocation) {
          return false;
        }
      }

      if (filter === 'registered') {
        return regs.has(event.id);
      }
      if (filter === 'free') {
        return event.price <= 0;
      }
      if (filter === 'paid') {
        return event.price > 0;
      }
      if (filter === 'available') {
        return event.placesRestantes > 0;
      }
      if (filter === 'full') {
        return event.placesRestantes <= 0;
      }
      return true;
    });
  });

  constructor() {
    this.handlePaymentReturn();
    this.loadEvents();
    this.loadMyRegistrations();
  }

  protected onSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement | null;
    this.searchQuery.set(target?.value ?? '');
  }

  protected dismissPaymentMessage(): void {
    this.paymentMessage.set(null);
    this.paymentStatus.set(null);
  }

  /** Affiche un bandeau informatif au retour de Stripe Checkout (la confirmation réelle vient du webhook). */
  private handlePaymentReturn(): void {
    const payment = this.route.snapshot.queryParamMap.get('payment');
    if (payment === 'success') {
      this.paymentStatus.set('success');
      this.paymentMessage.set(
        'Paiement enregistré ! La confirmation finale arrive via le webhook Stripe.',
      );
    } else if (payment === 'cancelled') {
      this.paymentStatus.set('cancelled');
      this.paymentMessage.set(
        'Paiement annulé. Votre place reste temporairement réservée tant que vous n’annulez pas l’inscription.',
      );
    }
  }

  protected formatPrice(priceInCents: number): string {
    if (priceInCents <= 0) {
      return 'Gratuit';
    }
    return `${(priceInCents / 100).toFixed(2).replace('.', ',')} €`;
  }

  protected occupancyPercent(event: EventItem): number {
    if (event.capacity <= 0) {
      return 100;
    }
    const taken = Math.max(0, event.capacity - event.placesRestantes);
    return Math.min(100, Math.round((taken / event.capacity) * 100));
  }

  protected isLowCapacity(event: EventItem): boolean {
    return event.placesRestantes > 0 && event.placesRestantes / Math.max(1, event.capacity) <= 0.25;
  }

  private loadEvents(): void {
    this.eventService.list().subscribe({
      next: (events) => {
        this.loadError.set(null);
        this.events.set(events);
      },
      error: () =>
        this.loadError.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }

  private loadMyRegistrations(): void {
    this.eventService.me().subscribe({
      next: (registrations) => {
        const map = new Map<number, Registration>();
        for (const r of registrations) {
          const id = Number(r.event.split('/').pop());
          if (!Number.isNaN(id)) {
            map.set(id, r);
          }
        }
        this.registrationsByEvent.set(map);
      },
      error: () => {
        this.registrationsByEvent.set(new Map());
      },
    });
  }

  protected isRegistering(id: number): boolean {
    return this.pendingIds().has(id);
  }

  protected isDownloading(registrationId: number): boolean {
    return this.downloadingIds().has(registrationId);
  }

  private startPending(eventId: number): void {
    this.pendingIds.update((ids) => new Set([...ids, eventId]));
  }

  private stopPending(eventId: number): void {
    this.pendingIds.update((ids) => {
      const next = new Set(ids);
      next.delete(eventId);
      return next;
    });
  }

  onRegister(eventId: number): void {
    if (this.isRegistering(eventId)) return;
    this.actionError.set(null);
    this.startPending(eventId);

    this.eventService.register(eventId).subscribe({
      next: (registration) => {
        this.stopPending(eventId);
        this.registrationsByEvent.update((map) => {
          const next = new Map(map);
          next.set(eventId, registration);
          return next;
        });
        this.events.update((current) =>
          current
            ? current.map((e) =>
                e.id === eventId
                  ? { ...e, placesRestantes: Math.max(0, e.placesRestantes - 1) }
                  : e,
              )
            : current,
        );

        // Pour un événement payant, l'API renvoie l'URL Stripe Checkout vers laquelle rediriger.
        if (registration.checkoutUrl) {
          this.redirectToUrl(registration.checkoutUrl);
        }
      },
      error: (err) => {
        this.stopPending(eventId);
        this.actionError.set(this.extractErrorMessage(err) ?? "Impossible de s'inscrire.");
        // Resynchronise la jauge en cas de refus concurrent (ex. dernière place prise entre-temps).
        this.loadEvents();
      },
    });
  }

  onUnregister(eventId: number): void {
    if (this.isRegistering(eventId)) return;
    this.actionError.set(null);
    this.startPending(eventId);

    this.eventService.me().subscribe({
      next: (registrations) => {
        const reg = registrations.find((r) => Number(r.event.split('/').pop()) === eventId);
        if (!reg) {
          this.stopPending(eventId);
          this.loadMyRegistrations();
          return;
        }
        this.eventService.unregister(reg.id).subscribe({
          next: () => {
            this.stopPending(eventId);
            this.registrationsByEvent.update((map) => {
              const next = new Map(map);
              next.delete(eventId);
              return next;
            });
            this.events.update((current) =>
              current
                ? current.map((e) =>
                    e.id === eventId ? { ...e, placesRestantes: e.placesRestantes + 1 } : e,
                  )
                : current,
            );
          },
          error: (err) => {
            this.stopPending(eventId);
            this.actionError.set(
              this.extractErrorMessage(err) ?? "Impossible d'annuler l'inscription.",
            );
          },
        });
      },
      error: () => {
        this.stopPending(eventId);
        this.actionError.set("Impossible d'annuler l'inscription.");
      },
    });
  }

  onDownloadTicket(registrationId: number): void {
    if (this.isDownloading(registrationId)) return;
    this.actionError.set(null);
    this.downloadingIds.update((ids) => new Set([...ids, registrationId]));

    this.eventService.downloadTicket(registrationId).subscribe({
      next: (blob) => {
        this.downloadingIds.update((ids) => {
          const next = new Set(ids);
          next.delete(registrationId);
          return next;
        });
        this.triggerBlobDownload(blob, `billet-eventflow-${registrationId}.pdf`);
      },
      error: () => {
        this.downloadingIds.update((ids) => {
          const next = new Set(ids);
          next.delete(registrationId);
          return next;
        });
        this.actionError.set('Impossible de télécharger le billet PDF.');
      },
    });
  }

  /** Libère l'URL blob juste après le clic pour éviter toute fuite mémoire côté navigateur. */
  protected triggerBlobDownload(blob: Blob, filename: string): void {
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    link.click();
    URL.revokeObjectURL(objectUrl);
  }

  protected redirectToUrl(url: string): void {
    window.location.assign(url);
  }

  /** Extrait le message d'erreur métier depuis les réponses ProblemDetails RFC 7807 ou Hydra. */
  private extractErrorMessage(err: unknown): string | null {
    if (err && typeof err === 'object' && 'error' in err) {
      const e = err as {
        error?: {
          detail?: string;
          description?: string;
          message?: string;
          ['hydra:description']?: string;
        };
      };
      return (
        e.error?.detail ??
        e.error?.description ??
        e.error?.['hydra:description'] ??
        e.error?.message ??
        null
      );
    }
    return null;
  }
}
