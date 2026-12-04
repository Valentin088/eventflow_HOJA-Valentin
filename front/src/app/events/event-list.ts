import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { EventItem, EventService, Registration } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (paymentMessage()) {
      <p class="notice" [class.success]="paymentStatus() === 'success'" role="status">
        {{ paymentMessage() }}
      </p>
    }

    @if (actionError()) {
      <p class="error" role="alert">{{ actionError() }}</p>
    }

    @if (loadError()) {
      <p class="error" role="alert">{{ loadError() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="muted">
              {{ formatPrice(event.price) }} · {{ event.placesRestantes }} place(s) restante(s) sur
              {{ event.capacity }}
            </p>

            @let reg = registrationsByEvent().get(event.id);
            @if (reg?.statut === 'confirmed') {
              <button
                class="btn cancel"
                [disabled]="isRegistering(event.id)"
                (click)="onUnregister(event.id)"
              >
                Annuler mon inscription
              </button>
              <span class="badge inscribed">Inscrit</span>
            } @else if (reg?.statut === 'pending') {
              <button
                class="btn cancel"
                [disabled]="isRegistering(event.id)"
                (click)="onUnregister(event.id)"
              >
                Annuler le paiement en attente
              </button>
              <span class="badge pending">Paiement en attente</span>
            } @else if (event.placesRestantes <= 0) {
              <span class="badge full">Complet</span>
            } @else {
              <button
                class="btn register"
                [disabled]="isRegistering(event.id)"
                (click)="onRegister(event.id)"
              >
                {{ event.price > 0 ? 'Payer et s’inscrire' : "S'inscrire" }}
              </button>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
        }
      </ul>
    }
  `,
})
export class EventList {
  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly loadError = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  protected readonly paymentStatus = signal<'success' | 'cancelled' | null>(null);
  protected readonly paymentMessage = signal<string | null>(null);

  private readonly eventService = inject(EventService);
  private readonly route = inject(ActivatedRoute);

  protected readonly registrationsByEvent = signal<Map<number, Registration>>(new Map());
  private readonly pendingIds = signal<Set<number>>(new Set());

  constructor() {
    this.handlePaymentReturn();
    this.loadEvents();
    this.loadMyRegistrations();
  }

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

        if (registration.checkoutUrl) {
          this.redirectToUrl(registration.checkoutUrl);
        }
      },
      error: (err) => {
        this.stopPending(eventId);
        this.actionError.set(this.extractErrorMessage(err) ?? "Impossible de s'inscrire.");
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

  protected redirectToUrl(url: string): void {
    window.location.assign(url);
  }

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
