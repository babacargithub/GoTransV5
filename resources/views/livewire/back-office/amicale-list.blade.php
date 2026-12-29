<div class="mx-auto w-full max-w-6xl">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Amicales</flux:heading>
            <flux:text class="mt-1">Les amicales partenaires, leur site et leur commission par billet</flux:text>
        </div>

        <div class="flex flex-wrap justify-end gap-2">
            @if (\App\Enums\PermissionName::ManageAmicalePayments->allowedForCurrentUser())
                <flux:button icon="banknotes" :href="route('back-office.amicale-payments.index')" wire:navigate>
                    Paiements
                </flux:button>
            @endif

            <flux:button variant="primary" icon="plus" wire:click="openCreateAmicale">
                Ajouter une amicale
            </flux:button>
        </div>
    </div>

    <x-flash-toasts />

    <flux:separator class="my-6" variant="subtle" />

    @if ($this->amicales->isEmpty())
        <flux:callout icon="information-circle">
            <flux:callout.heading>Aucune amicale</flux:callout.heading>
            <flux:callout.text>Ajoutez une première amicale pour lui ouvrir son site et son espace.</flux:callout.text>
        </flux:callout>
    @else
        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>Amicale</flux:table.column>
                    <flux:table.column>Site</flux:table.column>
                    <flux:table.column>Trajets</flux:table.column>
                    <flux:table.column>Départs</flux:table.column>
                    <flux:table.column>Partenariat</flux:table.column>
                    <flux:table.column>Billets payés</flux:table.column>
                    <flux:table.column>Statut</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->amicales as $amicale)
                        <flux:table.row wire:key="amicale-{{ $amicale->id }}">
                            <flux:table.cell variant="strong">
                                <div class="flex items-center gap-2">
                                    @if ($amicale->logo_url)
                                        <img src="{{ $amicale->logo_url }}" alt="Logo {{ $amicale->name }}" class="size-8 rounded object-contain">
                                    @endif
                                    {{ $amicale->name }}
                                </div>
                            </flux:table.cell>
                            <flux:table.cell class="font-mono text-xs">{{ $amicale->slug }}.{{ config('app.public_website_domain') }}</flux:table.cell>
                            <flux:table.cell class="text-xs">{{ $amicale->trajets->isEmpty() ? 'Tous les trajets' : $amicale->trajets->map(fn ($trajet) => $trajet->public_name ?? $trajet->name)->join(', ') }}</flux:table.cell>
                            <flux:table.cell class="text-xs">{{ $amicale->departs_count === 0 ? 'Tous' : $amicale->departs_count.' choisi(s)' }}</flux:table.cell>
                            <flux:table.cell class="text-xs">
                                {{ $amicale->partnership_type->label() }}
                                @if ($amicale->partnership_type === \App\Enums\AmicalePartnershipType::Commission)
                                    <div class="font-medium">{{ number_format($amicale->commission_per_ticket, 0, ',', ' ') }} FCFA / billet</div>
                                @elseif ($amicale->partnership_type === \App\Enums\AmicalePartnershipType::Bonus)
                                    <div class="font-medium">{{ number_format($amicale->bonus_amount, 0, ',', ' ') }} FCFA</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $amicale->paid_bookings_count }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge :color="$amicale->is_active ? 'green' : 'zinc'">{{ $amicale->is_active ? 'Active' : 'Désactivée' }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:button size="sm" variant="ghost" wire:click="openEditAmicale({{ $amicale->id }})">Modifier</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="openEditLogo({{ $amicale->id }})">Logo</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="openEditDeparts({{ $amicale->id }})">Départs</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="openEditTrajets({{ $amicale->id }})">Trajets</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="toggleAmicaleActive({{ $amicale->id }})" wire:confirm="{{ $amicale->is_active ? 'Désactiver cette amicale ? Son site et son espace ne seront plus accessibles.' : 'Réactiver cette amicale ?' }}">
                                    {{ $amicale->is_active ? 'Désactiver' : 'Activer' }}
                                </flux:button>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    <flux:modal wire:model.self="showAmicaleModal" wire:key="amicale-modal" class="w-full max-w-xl">
        <form wire:submit="saveAmicale" class="space-y-6">
            <flux:heading size="lg">Ajouter une amicale</flux:heading>

            <flux:field>
                <flux:label>Nom</flux:label>
                <flux:input wire:model="amicaleName" placeholder="Amicale des étudiants de ..." />
                <flux:error name="amicaleName" />
            </flux:field>

            <flux:field>
                <flux:label>Sous-domaine</flux:label>
                <flux:input wire:model="amicaleSlug" class="font-mono" placeholder="amicalex" />
                <flux:description>Son site sera « sous-domaine.{{ config('app.public_website_domain') }} ».</flux:description>
                <flux:error name="amicaleSlug" />
            </flux:field>

            <flux:field>
                <flux:label>Message de bienvenue</flux:label>
                <flux:input wire:model="welcomeMessage" placeholder="Facultatif : phrase affichée sous le nom de l'amicale" />
                <flux:error name="welcomeMessage" />
            </flux:field>

            <flux:field>
                <flux:label>Logo</flux:label>
                @if ($newAmicaleLogoUpload?->isPreviewable())
                    <img src="{{ $newAmicaleLogoUpload->temporaryUrl() }}" alt="Aperçu du logo" class="h-16 rounded object-contain">
                @endif
                <input type="file" wire:model="newAmicaleLogoUpload" accept="image/png,image/jpeg,image/webp" class="block w-full text-sm">
                <flux:description>Facultatif. PNG, JPG ou WebP, 2 Mo maximum.</flux:description>
                <flux:error name="newAmicaleLogoUpload" />
            </flux:field>

            <flux:radio.group wire:model.live="partnershipType" label="Type de partenariat">
                @foreach (\App\Enums\AmicalePartnershipType::cases() as $partnershipTypeOption)
                    <flux:radio :value="$partnershipTypeOption->value" :label="$partnershipTypeOption->label()" />
                @endforeach
            </flux:radio.group>
            <flux:error name="partnershipType" />

            @if ($partnershipType === 'commission')
                <flux:field>
                    <flux:label>Commission par billet (FCFA)</flux:label>
                    <flux:input wire:model="commissionPerTicket" type="number" min="0" inputmode="numeric" />
                    <flux:error name="commissionPerTicket" />
                </flux:field>
            @elseif ($partnershipType === 'bonus')
                <flux:field>
                    <flux:label>Montant du bonus fixe (FCFA)</flux:label>
                    <flux:input wire:model="bonusAmount" type="number" min="0" inputmode="numeric" />
                    <flux:error name="bonusAmount" />
                </flux:field>
            @else
                <flux:text>Cette amicale ne gagne rien : elle bénéficie de meilleures conditions de voyage (ex. bus directs sans arrêt).</flux:text>
            @endif

            <flux:checkbox.group wire:model="servedTrajetIds" label="Trajets proposés" description="Aucun coché : tous les trajets sont proposés.">
                @foreach ($this->trajetOptions as $trajetOption)
                    <flux:checkbox :value="(string) $trajetOption->id" :label="$trajetOption->public_name ?? $trajetOption->name" wire:key="trajet-option-{{ $trajetOption->id }}" />
                @endforeach
            </flux:checkbox.group>

            <div class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:text class="font-medium">Compte de l'amicale</flux:text>
                <div class="grid gap-6 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>Identifiant</flux:label>
                        <flux:input wire:model="accountUsername" autocomplete="off" />
                        <flux:error name="accountUsername" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Mot de passe</flux:label>
                        <flux:input wire:model="accountPassword" type="password" autocomplete="new-password" />
                        <flux:error name="accountPassword" />
                    </flux:field>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="closeAmicaleModal">Annuler</flux:button>
                <flux:button type="submit" variant="primary">Créer l'amicale</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showTrajetsModal" wire:key="amicale-trajets-modal" class="w-full max-w-md">
        <form wire:submit="saveServedTrajets" class="space-y-6">
            <flux:heading size="lg">Trajets de l'amicale</flux:heading>


            <flux:checkbox.group wire:model="servedTrajetIds" label="Trajets proposés" description="Aucun coché : tous les trajets sont proposés.">
                @foreach ($this->trajetOptions as $trajetOption)
                    <flux:checkbox :value="(string) $trajetOption->id" :label="$trajetOption->public_name ?? $trajetOption->name" wire:key="edit-trajet-option-{{ $trajetOption->id }}" />
                @endforeach
            </flux:checkbox.group>

            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="closeEditTrajets">Annuler</flux:button>
                <flux:button type="submit" variant="primary">Enregistrer</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showLogoModal" wire:key="amicale-logo-modal" class="w-full max-w-md">
        <form wire:submit="saveLogo" class="space-y-6">
            <flux:heading size="lg">Logo de l'amicale</flux:heading>

            @if ($this->editingLogoAmicale?->logo_url && ! $logoUpload)
                <img src="{{ $this->editingLogoAmicale->logo_url }}" alt="Logo actuel" class="h-20 rounded object-contain">
            @elseif ($logoUpload?->isPreviewable())
                <img src="{{ $logoUpload->temporaryUrl() }}" alt="Aperçu du logo" class="h-20 rounded object-contain">
            @endif

            <flux:field>
                <flux:label>Nouveau logo</flux:label>
                <input type="file" wire:model="logoUpload" accept="image/png,image/jpeg,image/webp" class="block w-full text-sm">
                <flux:description>PNG, JPG ou WebP, 2 Mo maximum. Affiché sur le site de l'amicale.</flux:description>
                <flux:error name="logoUpload" />
            </flux:field>

            <div class="flex justify-between gap-2">
                @if ($this->editingLogoAmicale?->logo_url)
                    <flux:button type="button" variant="danger" wire:click="removeLogo" wire:confirm="Retirer le logo de cette amicale ?">Retirer</flux:button>
                @else
                    <span></span>
                @endif
                <div class="flex gap-2">
                    <flux:button type="button" wire:click="closeEditLogo">Annuler</flux:button>
                    <flux:button type="submit" variant="primary">Enregistrer</flux:button>
                </div>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showDepartsModal" wire:key="amicale-departs-modal" class="w-full max-w-3xl">
        <form wire:submit="saveServedDeparts" class="space-y-6">
            <flux:heading size="lg">Départs de l'amicale</flux:heading>
            <flux:text>Pour chaque trajet, cochez les départs proposés sur le site de l'amicale et, si besoin, le nom sous lequel ils y sont affichés et un prix spécial du billet (sans les frais de paiement). Sans prix spécial, le prix habituel du départ s'applique. Seuls les départs cochés sont proposés sur le site de l'amicale : un départ non coché n'y apparaît pas. Les départs « Amicales uniquement » ne sont jamais proposés sur le site principal.</flux:text>

            <div class="max-h-[60vh] space-y-6 overflow-y-auto pr-1">
                @forelse ($this->departOptionsByTrajet as $trajetLabel => $departOptions)
                    <div class="space-y-2" wire:key="depart-trajet-{{ $trajetLabel }}">
                        <flux:heading>{{ $trajetLabel }}</flux:heading>

                        @foreach ($departOptions as $departOption)
                            <div class="flex flex-col gap-2 rounded-lg border border-zinc-200 p-3 sm:flex-row sm:items-center dark:border-zinc-700" wire:key="depart-option-{{ $departOption->id }}">
                                <flux:checkbox wire:model.live="departSelections.{{ $departOption->id }}.enabled" :label="$departOption->name" class="sm:w-1/2" />
                                @if ($departOption->isAmicaleOnly())
                                    <flux:badge color="amber" size="sm">Amicales uniquement</flux:badge>
                                @endif
                                @if ($departSelections[$departOption->id]['enabled'] ?? false)
                                    <div class="flex flex-col gap-2 sm:w-1/2">
                                        <flux:input wire:model="departSelections.{{ $departOption->id }}.name" placeholder="Nom affiché sur le site de l'amicale (optionnel)" />
                                        <flux:input wire:model="departSelections.{{ $departOption->id }}.price" type="number" min="1" inputmode="numeric" placeholder="Prix spécial du billet en FCFA (optionnel)" />
                                    </div>
                                @endif
                            </div>
                            <flux:error name="departSelections.{{ $departOption->id }}.name" />
                            <flux:error name="departSelections.{{ $departOption->id }}.price" />
                        @endforeach
                    </div>
                @empty
                    <flux:text>Aucun départ à venir pour les trajets de cette amicale.</flux:text>
                @endforelse
            </div>

            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="closeEditDeparts">Annuler</flux:button>
                <flux:button type="submit" variant="primary">Enregistrer</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showEditAmicaleModal" wire:key="amicale-edit-modal" class="w-full max-w-xl">
        <form wire:submit="saveEditedAmicale" class="space-y-6">
            <flux:heading size="lg">Modifier l'amicale</flux:heading>

            <flux:field>
                <flux:label>Nom</flux:label>
                <flux:input wire:model="editAmicaleName" />
                <flux:error name="editAmicaleName" />
            </flux:field>

            <flux:field>
                <flux:label>Message de bienvenue</flux:label>
                <flux:input wire:model="editWelcomeMessage" placeholder="Facultatif : phrase affichée sous le nom de l'amicale" />
                <flux:error name="editWelcomeMessage" />
            </flux:field>

            <flux:radio.group wire:model.live="editPartnershipType" label="Type de partenariat">
                @foreach (\App\Enums\AmicalePartnershipType::cases() as $partnershipTypeOption)
                    <flux:radio :value="$partnershipTypeOption->value" :label="$partnershipTypeOption->label()" />
                @endforeach
            </flux:radio.group>
            <flux:error name="editPartnershipType" />

            @if ($editPartnershipType === 'commission')
                <flux:field>
                    <flux:label>Commission par billet (FCFA)</flux:label>
                    <flux:input wire:model="editCommissionPerTicket" type="number" min="0" inputmode="numeric" />
                    <flux:error name="editCommissionPerTicket" />
                </flux:field>
            @elseif ($editPartnershipType === 'bonus')
                <flux:field>
                    <flux:label>Montant du bonus fixe (FCFA)</flux:label>
                    <flux:input wire:model="editBonusAmount" type="number" min="0" inputmode="numeric" />
                    <flux:error name="editBonusAmount" />
                </flux:field>
            @endif

            <flux:callout variant="warning" icon="exclamation-triangle">
                <flux:callout.text>Le solde de l'amicale est calculé en direct : changer le type ou le montant s'applique aussi aux billets déjà vendus. Le sous-domaine ne peut pas être modifié.</flux:callout.text>
            </flux:callout>

            <div class="flex justify-end gap-2">
                <flux:button type="button" wire:click="closeEditAmicale">Annuler</flux:button>
                <flux:button type="submit" variant="primary">Enregistrer</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
