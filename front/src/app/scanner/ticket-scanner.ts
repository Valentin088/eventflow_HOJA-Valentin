import { DatePipe } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, ElementRef, inject, signal, viewChild } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import jsQR from 'jsqr';
import { catchError, firstValueFrom, of } from 'rxjs';

const OFFLINE_QUEUE_KEY = 'eventflow.offlineScans';

export interface ScanResponse {
  status: 'valid' | 'already_used' | 'unknown' | 'invalid' | 'queued_offline';
  message: string;
  ticketCode: string;
  scannedAt?: string;
  eventTitle?: string | null;
  participant?: string | null;
}

export interface OfflineScanItem {
  ticketCode: string;
  scannedAt: string;
}

@Component({
  selector: 'app-ticket-scanner',
  imports: [ReactiveFormsModule, DatePipe],
  template: `
    <div class="page-header">
      <div>
        <h1>Contrôle des billets</h1>
        <p class="page-subtitle">
          Scannez le QR code d’un participant via la caméra ou saisissez l’identifiant du billet.
        </p>
      </div>

      <div class="stats-strip">
        <div class="stat-card">
          <span class="online-pill" [class.offline]="!isOnline()">
            {{ isOnline() ? 'En ligne' : 'Hors-ligne' }}
          </span>
          <span class="stat-label">État réseau</span>
        </div>
        <div class="stat-card">
          <span class="stat-value">{{ offlineQueue().length }}</span>
          <span class="stat-label">En file hors-ligne</span>
        </div>
      </div>
    </div>

    @if (offlineQueue().length > 0) {
      <div class="banner notice" role="status">
        <span class="banner-content">
          {{ offlineQueue().length }} scan(s) mémorisé(s) hors-ligne en attente de synchronisation.
        </span>
        <button
          type="button"
          class="btn-sync"
          [disabled]="!isOnline() || syncing()"
          (click)="syncOfflineQueue()"
        >
          {{ syncing() ? 'Synchronisation…' : 'Synchroniser maintenant' }}
        </button>
      </div>
    }

    @if (cameraError()) {
      <div class="banner error" role="alert">
        <span class="banner-content">{{ cameraError() }}</span>
        <button
          type="button"
          class="banner-dismiss"
          aria-label="Fermer l'alerte caméra"
          (click)="cameraError.set(null)"
        >
          ×
        </button>
      </div>
    }

    <div class="scanner-grid">
      <section class="card scanner-card">
        <div class="card-top">
          <h2>Lecteur caméra QR</h2>
          @if (cameraActive()) {
            <button type="button" class="btn cancel" (click)="stopCamera()">Arrêter</button>
          } @else {
            <button type="button" class="btn-camera" (click)="startCamera()">
              Démarrer la caméra
            </button>
          }
        </div>

        <div class="camera-frame" [class.active]="cameraActive()">
          <video #videoElement playsinline muted></video>
          @if (!cameraActive()) {
            <div class="camera-placeholder">
              <p>Caméra inactive. Appuyez sur « Démarrer la caméra » pour scanner.</p>
            </div>
          }
        </div>

        <form [formGroup]="manualForm" (ngSubmit)="submitManualScan()" class="manual-scan-form">
          <div class="field">
            <label for="ticketCode">Ou saisir / coller le code billet (UUID)</label>
            <div class="manual-row">
              <input
                id="ticketCode"
                type="text"
                formControlName="ticketCode"
                placeholder="ex. 876fda66-85e5-4eb2-8563-68506f5b0022"
              />
              <button type="submit" [disabled]="manualForm.invalid || scanning()">
                {{ scanning() ? 'Validation…' : 'Valider' }}
              </button>
            </div>
          </div>
        </form>
      </section>

      <section class="card result-card">
        <h2>Résultat du contrôle</h2>

        @if (lastResult(); as res) {
          <div class="scan-result" [class]="res.status" role="status">
            <div class="scan-status-title">{{ res.message }}</div>
            <p class="scan-meta">
              <strong>Code :</strong> <code>{{ res.ticketCode }}</code>
            </p>
            @if (res.eventTitle) {
              <p class="scan-meta"><strong>Événement :</strong> {{ res.eventTitle }}</p>
            }
            @if (res.participant) {
              <p class="scan-meta"><strong>Participant :</strong> {{ res.participant }}</p>
            }
            @if (res.scannedAt) {
              <p class="scan-meta">
                <strong>Horodatage :</strong> {{ res.scannedAt | date: 'dd/MM/yyyy HH:mm:ss' }}
              </p>
            }
          </div>
        } @else {
          <p class="muted">Aucun billet contrôlé pour le moment.</p>
        }

        @if (history().length > 0) {
          <h3 class="history-title">Derniers contrôles</h3>
          <ul class="history-list">
            @for (item of history(); track $index) {
              <li class="history-item">
                <span class="badge" [class]="badgeClass(item.status)">
                  {{ statusLabel(item.status) }}
                </span>
                <span class="history-code">{{ item.ticketCode }}</span>
              </li>
            }
          </ul>
        }
      </section>
    </div>
  `,
})
/**
 * Page de contrôle QR (ROLE_SCANNER / ROLE_ADMIN) : lecture caméra via jsQR,
 * saisie manuelle et file hors-ligne dans localStorage avec resynchronisation au retour réseau.
 */
export class TicketScanner {
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  private readonly videoElement = viewChild<ElementRef<HTMLVideoElement>>('videoElement');

  protected readonly isOnline = signal(typeof navigator !== 'undefined' ? navigator.onLine : true);
  protected readonly cameraActive = signal(false);
  protected readonly cameraError = signal<string | null>(null);
  protected readonly scanning = signal(false);
  protected readonly syncing = signal(false);
  protected readonly lastResult = signal<ScanResponse | null>(null);
  protected readonly history = signal<ScanResponse[]>([]);
  protected readonly offlineQueue = signal<OfflineScanItem[]>(this.readOfflineQueue());

  protected readonly manualForm = inject(FormBuilder).nonNullable.group({
    ticketCode: ['', [Validators.required, Validators.minLength(4)]],
  });

  private mediaStream: MediaStream | null = null;
  private rafId: number | null = null;
  private canvas: HTMLCanvasElement | null = null;
  private lastDecodedCode = '';
  private lastDecodedAt = 0;

  constructor() {
    const onOnline = () => {
      this.isOnline.set(true);
      void this.syncOfflineQueue();
    };
    const onOffline = () => this.isOnline.set(false);

    // Écoute les transitions réseau pour synchroniser automatiquement la file dès le retour en ligne.
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);

    this.destroyRef.onDestroy(() => {
      window.removeEventListener('online', onOnline);
      window.removeEventListener('offline', onOffline);
      this.stopCamera();
    });
  }

  async startCamera(): Promise<void> {
    this.cameraError.set(null);
    if (!navigator.mediaDevices?.getUserMedia) {
      this.cameraError.set(
        "La caméra n'est pas disponible dans ce navigateur (HTTPS requis hors localhost).",
      );
      return;
    }

    try {
      this.mediaStream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: 'environment' },
      });
      const video = this.videoElement()?.nativeElement;
      if (!video) {
        this.stopCamera();
        return;
      }
      video.srcObject = this.mediaStream;
      await video.play();
      this.cameraActive.set(true);
      this.scanFrame();
    } catch {
      this.cameraError.set("Impossible d'accéder à la caméra. Vérifiez les permissions.");
      this.stopCamera();
    }
  }

  stopCamera(): void {
    if (this.rafId !== null) {
      cancelAnimationFrame(this.rafId);
      this.rafId = null;
    }
    if (this.mediaStream) {
      for (const track of this.mediaStream.getTracks()) {
        track.stop();
      }
      this.mediaStream = null;
    }
    const video = this.videoElement()?.nativeElement;
    if (video) {
      video.srcObject = null;
    }
    this.cameraActive.set(false);
  }

  private scanFrame(): void {
    if (!this.cameraActive()) return;

    const video = this.videoElement()?.nativeElement;
    if (video && video.readyState >= HTMLMediaElement.HAVE_ENOUGH_DATA) {
      const width = video.videoWidth;
      const height = video.videoHeight;
      if (width > 0 && height > 0) {
        if (!this.canvas) {
          this.canvas = document.createElement('canvas');
        }
        this.canvas.width = width;
        this.canvas.height = height;
        const ctx = this.canvas.getContext('2d', { willReadFrequently: true });
        if (ctx) {
          ctx.drawImage(video, 0, 0, width, height);
          const imageData = ctx.getImageData(0, 0, width, height);
          const decoded = jsQR(imageData.data, width, height);
          if (decoded?.data) {
            const now = Date.now();
            // Anti-rebond de 3 s sur un même QR code afin d'éviter des appels HTTP en boucle à 60 FPS.
            if (decoded.data !== this.lastDecodedCode || now - this.lastDecodedAt > 3000) {
              this.lastDecodedCode = decoded.data;
              this.lastDecodedAt = now;
              void this.processTicketCode(decoded.data);
            }
          }
        }
      }
    }

    this.rafId = requestAnimationFrame(() => this.scanFrame());
  }

  submitManualScan(): void {
    if (this.manualForm.invalid) return;
    const code = this.manualForm.getRawValue().ticketCode.trim();
    if (!code) return;
    this.manualForm.reset();
    void this.processTicketCode(code);
  }

  async processTicketCode(rawCode: string): Promise<void> {
    const ticketCode = rawCode.trim();
    if (!ticketCode || this.scanning()) return;

    // Capture l'horodatage exact du passage pour le conserver en cas de file hors-ligne.
    const scannedAt = new Date().toISOString();
    if (!this.isOnline()) {
      this.enqueueOffline(ticketCode, scannedAt);
      return;
    }

    this.scanning.set(true);
    try {
      const result = await this.sendScanRequest(ticketCode);
      this.recordResult(result);
    } finally {
      this.scanning.set(false);
    }
  }

  async syncOfflineQueue(): Promise<void> {
    const queue = this.offlineQueue();
    if (queue.length === 0 || !this.isOnline() || this.syncing()) return;

    this.syncing.set(true);
    const remaining: OfflineScanItem[] = [];

    try {
      for (const item of queue) {
        const result = await this.sendScanRequest(item.ticketCode, item.scannedAt);
        if (result.status === 'queued_offline') {
          remaining.push(item);
        } else {
          this.recordResult(result);
        }
      }
      this.saveOfflineQueue(remaining);
    } finally {
      this.syncing.set(false);
    }
  }

  /** Envoie la requête de validation ; si le réseau coupe (status 0), bascule automatiquement en file locale. */
  private async sendScanRequest(ticketCode: string, scannedAt?: string): Promise<ScanResponse> {
    const body = scannedAt ? { ticketCode, scannedAt } : { ticketCode };
    const response = await firstValueFrom(
      this.http.post<ScanResponse>('/api/tickets/scan', body).pipe(
        catchError((err: unknown) => {
          if (err instanceof HttpErrorResponse) {
            if (err.status === 0) {
              this.isOnline.set(false);
              this.enqueueOffline(ticketCode, scannedAt ?? new Date().toISOString());
              return of<ScanResponse>({
                status: 'queued_offline',
                message: 'Hors-ligne : scan mémorisé pour synchronisation ultérieure.',
                ticketCode,
              });
            }
            const payload = err.error as Partial<ScanResponse> | null;
            return of<ScanResponse>({
              status: payload?.status ?? 'unknown',
              message: payload?.message ?? 'Billet invalide ou inconnu.',
              ticketCode: payload?.ticketCode ?? ticketCode,
              scannedAt: payload?.scannedAt,
              eventTitle: payload?.eventTitle,
              participant: payload?.participant,
            });
          }
          return of<ScanResponse>({
            status: 'unknown',
            message: 'Erreur inattendue lors du contrôle.',
            ticketCode,
          });
        }),
      ),
    );
    return response;
  }

  private enqueueOffline(ticketCode: string, scannedAt: string): void {
    const current = this.offlineQueue();
    if (!current.some((item) => item.ticketCode === ticketCode)) {
      this.saveOfflineQueue([...current, { ticketCode, scannedAt }]);
    }
    this.recordResult({
      status: 'queued_offline',
      message: 'Hors-ligne : scan mémorisé pour synchronisation ultérieure.',
      ticketCode,
      scannedAt,
    });
  }

  private recordResult(result: ScanResponse): void {
    this.lastResult.set(result);
    this.history.update((items) => [result, ...items].slice(0, 8));
  }

  private readOfflineQueue(): OfflineScanItem[] {
    try {
      const raw = localStorage.getItem(OFFLINE_QUEUE_KEY);
      return raw ? (JSON.parse(raw) as OfflineScanItem[]) : [];
    } catch {
      return [];
    }
  }

  private saveOfflineQueue(items: OfflineScanItem[]): void {
    this.offlineQueue.set(items);
    localStorage.setItem(OFFLINE_QUEUE_KEY, JSON.stringify(items));
  }

  protected statusLabel(status: ScanResponse['status']): string {
    switch (status) {
      case 'valid':
        return 'Valide';
      case 'already_used':
        return 'Déjà utilisé';
      case 'queued_offline':
        return 'Hors-ligne';
      default:
        return 'Refusé';
    }
  }

  protected badgeClass(status: ScanResponse['status']): string {
    switch (status) {
      case 'valid':
        return 'inscribed';
      case 'already_used':
      case 'queued_offline':
        return 'pending';
      default:
        return 'full';
    }
  }
}
