import { Routes } from '@angular/router';
import { authGuard } from './core/auth.guard';
import { scannerGuard } from './core/scanner.guard';
import { EventList } from './events/event-list';
import { Login } from './login/login';

export const routes: Routes = [
  { path: 'login', component: Login, title: 'Connexion · EventFlow' },
  {
    path: 'events',
    component: EventList,
    canActivate: [authGuard],
    title: 'Événements · EventFlow',
  },
  {
    path: 'scan',
    loadComponent: () => import('./scanner/ticket-scanner').then((m) => m.TicketScanner),
    canActivate: [scannerGuard],
    title: 'Contrôle des billets · EventFlow',
  },
  { path: '', pathMatch: 'full', redirectTo: 'events' },
  { path: '**', redirectTo: 'events' },
];
