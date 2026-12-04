import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { EventItem, EventService, Registration } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="muted">
              {{ event.placesRestantes }} place(s) restante(s) sur {{ event.capacity }}
            </p>

            @if (userRegisteredIds().has(event.id)) {
              <button
                class="btn cancel"
                (click)="onUnregister(event.id)"
              >
                Annuler mon inscription
              </button>
              <span class="badge inscribed">Inscrit</span>
            } @else if (event.placesRestantes <= 0) {
              <span class="badge full">Complet</span>
            } @else {
              <button class="btn register" (click)="onRegister(event.id)">
                S'inscrire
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
  protected readonly error = signal<string | null>(null);

  private readonly eventService = inject(EventService);

  private readonly registeredIds = signal<Set<number>>(new Set());
  protected readonly userRegisteredIds = this.registeredIds.asReadonly();

  private readonly registering = signal<Set<number>>(new Set());

  constructor() {
    this.loadEvents();
    this.loadMyRegistrations();
  }

  private loadEvents(): void {
    this.eventService.list().subscribe({
      next: (events) => this.events.set(events),
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }

  private loadMyRegistrations(): void {
    this.eventService.me().subscribe({
      next: (registrations) => {
        const ids = new Set(
          registrations
            .map((r) => Number(r.event.split('/').pop()))
            .filter((id) => !Number.isNaN(id)),
        );
        this.registeredIds.set(ids);
      },
      error: () => {
        // En cas d'erreur (401 etc.), on considère qu'aucune inscription n'est connue
        this.registeredIds.set(new Set());
      },
    });
  }

  private isRegistering(id: number): boolean {
    return this.registering().has(id);
  }

  onRegister(eventId: number): void {
    if (this.isRegistering(eventId)) return;
    this.registering.update((ids) => new Set([...ids, eventId]));

    this.eventService.register(eventId).subscribe({
      next: () => {
        this.registering.update((ids) => {
          const next = new Set(ids);
          next.delete(eventId);
          return next;
        });
        this.registeredIds.update((ids) => {
          const next = new Set(ids);
          next.add(eventId);
          return next;
        });
        this.events.update((current) => {
          if (!current) return current;
          return current.map((e) =>
            e.id === eventId ? { ...e, placesRestantes: Math.max(0, e.placesRestantes - 1) } : e,
          );
        });
      },
      error: (err) => {
        this.registering.update((ids) => {
          const next = new Set(ids);
          next.delete(eventId);
          return next;
        });
        this.error.set(this.extractErrorMessage(err) ?? "Impossible de s'inscrire.");
      },
    });
  }

  onUnregister(eventId: number): void {
    if (this.isRegistering(eventId)) return;
    this.registering.update((ids) => new Set([...ids, eventId]));

    // On récupère l'ID de l'inscription pour cet événement
    this.eventService.me().subscribe({
      next: (registrations) => {
        const reg = registrations.find((r) => Number(r.event.split('/').pop()) === eventId);
        if (!reg) {
          this.registering.update((ids) => {
            const next = new Set(ids);
            next.delete(eventId);
            return next;
          });
          return;
        }
        this.eventService.unregister(reg.id).subscribe({
          next: () => {
            this.registering.update((ids) => {
              const next = new Set(ids);
              next.delete(eventId);
              return next;
            });
            this.registeredIds.update((ids) => {
              const next = new Set(ids);
              next.delete(eventId);
              return next;
            });
            this.refreshEventPlaces(eventId);
          },
          error: () => {
            this.registering.update((ids) => {
              const next = new Set(ids);
              next.delete(eventId);
              return next;
            });
            this.error.set('Impossible d\'annuler l\'inscription.');
          },
        });
      },
      error: () => {
        this.registering.update((ids) => {
          const next = new Set(ids);
          next.delete(eventId);
          return next;
        });
        this.error.set('Impossible d\'annuler l\'inscription.');
      },
    });
  }

  private refreshEventPlaces(eventId: number): void {
    this.events.update((current) => {
      if (!current) return current;
      return current.map((e) =>
        e.id === eventId ? { ...e, placesRestantes: Math.max(0, e.placesRestantes + 1) } : e,
      );
    });
  }

  private extractErrorMessage(err: unknown): string | null {
    if (err && typeof err === 'object' && 'error' in err) {
      const e = err as { error?: { message?: string; ['hydra:description']?: string } };
      return e.error?.message ?? e.error?.['hydra:description'] ?? null;
    }
    return null;
  }
}
