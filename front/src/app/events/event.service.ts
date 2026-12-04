import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable } from 'rxjs';

/** Forme d'un Event renvoyé par l'API (voir api/src/Entity/Event.php). */
export interface EventItem {
  id: number;
  title: string;
  description: string | null;
  startsAt: string;
  location: string;
  capacity: number;
  placesRestantes: number;
  price: number;
}

/** Forme d'une inscription renvoyée par l'API. */
export interface Registration {
  id: number;
  event: string; // IRI de l'événement (/api/events/1)
  statut: string;
  registeredAt: string;
  checkoutUrl?: string | null;
  ticketCode?: string | null;
  ticketSentAt?: string | null;
}

/** Collection au format JSON-LD / Hydra renvoyée par API Platform. */
interface HydraCollection<T> {
  member: T[];
  totalItems: number;
}

@Injectable({ providedIn: 'root' })
export class EventService {
  private readonly http = inject(HttpClient);

  list(): Observable<EventItem[]> {
    return this.http
      .get<HydraCollection<EventItem>>('/api/events')
      .pipe(map((collection) => collection.member));
  }

  /** S'inscrire à un événement. */
  register(eventId: number): Observable<Registration> {
    return this.http.post<Registration>('/api/registrations', {
      event: `/api/events/${eventId}`,
    });
  }

  /** Annuler son inscription à un événement. */
  unregister(registrationId: number): Observable<void> {
    return this.http.delete<void>(`/api/registrations/${registrationId}`);
  }

  /** Récupère les inscriptions de l'utilisateur connecté. */
  me(): Observable<Registration[]> {
    return this.http
      .get<HydraCollection<Registration>>('/api/registrations')
      .pipe(map((collection) => collection.member));
  }

  /** Télécharge le billet PDF d'une inscription confirmée. */
  downloadTicket(registrationId: number): Observable<Blob> {
    return this.http.get(`/api/registrations/${registrationId}/ticket`, {
      responseType: 'blob',
    });
  }
}
