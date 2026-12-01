# Pozwala aplikacji z Microsoft Entra wysylac poczte TYLKO z jednej skrzynki (RBAC for Applications
# w Exchange Online). Uruchamia wlasciciel w swoim oknie PowerShell; skrypt otworzy okno logowania
# do Microsoft 365 (konto administratora).
#
# Przyklad:
#   powershell -ExecutionPolicy Bypass -File C:\Projects\kalmed-shared\tools\authorize-mailbox.ps1 `
#       -AppId 00000000-0000-0000-0000-000000000000 -ObjectId 11111111-1111-1111-1111-111111111111 `
#       -Mailbox reception@kalmed.co.uk -Label "KAL-Med Mail kalmed.co.uk" -OtherMailbox rejestracja@kalmed.co.uk
#
# Komunikaty sa bez polskich znakow celowo: Windows PowerShell 5.1 zle czyta pliki UTF-8 bez BOM.

param(
    [Parameter(Mandatory = $true)][string]$AppId,      # "Application (client) ID" aplikacji
    [Parameter(Mandatory = $true)][string]$ObjectId,   # "Object ID" ze strony Enterprise application (nie z App registration)
    [Parameter(Mandatory = $true)][string]$Mailbox,    # skrzynka, z ktorej aplikacja ma wysylac
    [string]$Label = "KAL-Med Mail",                   # nazwa zakresu i przypisania w Exchange
    [string]$OtherMailbox = "",                        # opcjonalnie: inna skrzynka, dla ktorej wynik ma byc False
    [switch]$EnableCustomization                       # zgoda wlasciciela na jednorazowe Enable-OrganizationCustomization
)

$ErrorActionPreference = "Stop"

if (-not (Get-Module -ListAvailable -Name ExchangeOnlineManagement)) {
    Write-Host "Instaluje modul ExchangeOnlineManagement (jednorazowo, dla biezacego uzytkownika)..."
    # -AllowClobber: modul wymaga nowszego PackageManagement niz wbudowany w Windows (1.0.0.1);
    # bez tej flagi stary PowerShellGet odmawia instalacji ("CommandAlreadyAvailable").
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
    Install-Module ExchangeOnlineManagement -Scope CurrentUser -Force -AllowClobber
}
Import-Module ExchangeOnlineManagement

Write-Host "Logowanie do Exchange Online - zaloguj sie kontem administratora w oknie, ktore sie otworzy."
# -DisableWAM: logowanie w zwyklym oknie zamiast przez posrednika kont Windows (WAM). WAM zawodzi,
# gdy PowerShell dziala na innym koncie niz zalogowane do Windows (np. "Uruchom jako administrator"
# z kontem LocalAdmin): blad 0x80070520 "A specified logon session does not exist".
$connectArgs = @{ ShowBanner = $false }
if ((Get-Command Connect-ExchangeOnline).Parameters.ContainsKey('DisableWAM')) { $connectArgs['DisableWAM'] = $true }
Connect-ExchangeOnline @connectArgs

# 1. Skrzynka musi istniec, a podany adres musi byc jej adresem glownym (nie aliasem).
$mbx = Get-EXOMailbox -Identity $Mailbox
Write-Host ("Skrzynka: {0} | rodzaj: {1}" -f $mbx.PrimarySmtpAddress, $mbx.RecipientTypeDetails)
if ($mbx.PrimarySmtpAddress -ne $Mailbox) {
    throw "Adres $Mailbox jest aliasem skrzynki $($mbx.PrimarySmtpAddress). Przerwano - nic nie zostalo zmienione. Przekaz ten komunikat agentowi."
}

# 2. Wskaznik na aplikacje w Exchange Online.
$sp = Get-ServicePrincipal -Identity $ObjectId -ErrorAction SilentlyContinue
if (-not $sp) {
    New-ServicePrincipal -AppId $AppId -ObjectId $ObjectId -DisplayName $Label | Out-Null
    Write-Host "Utworzono wskaznik aplikacji w Exchange Online."
} else {
    Write-Host "Wskaznik aplikacji juz istnieje."
}

# 2a. Organizacja musi miec wlaczone "dostosowywanie" (Enable-OrganizationCustomization), inaczej
#     Exchange odmawia tworzenia zakresow i przypisan rol. To jednorazowa zmiana dla calej organizacji,
#     dlatego skrypt robi ja tylko za zgoda wlasciciela (przelacznik -EnableCustomization).
#     IsDehydrated = True znaczy: polecenie nigdy nie bylo uruchomione.
$justEnabled = $false
if ((Get-OrganizationConfig).IsDehydrated) {
    if (-not $EnableCustomization) {
        Write-Host ""
        Write-Host "STOP: organizacja Exchange Online nie ma wlaczonego dostosowywania (IsDehydrated = True)."
        Write-Host "Bez tego Exchange nie pozwala utworzyc zakresu ani przypisania roli. W Exchange nie zmieniono nic wiecej."
        Write-Host "Aby skrypt wlaczyl je sam, uruchom to samo polecenie z dopisanym na koncu: -EnableCustomization"
        Disconnect-ExchangeOnline -Confirm:$false
        exit 1
    }
    Write-Host "Wlaczam dostosowywanie organizacji (Enable-OrganizationCustomization, jednorazowo)..."
    Enable-OrganizationCustomization
    $justEnabled = $true
    Write-Host "Wlaczono."
} else {
    Write-Host "Dostosowywanie organizacji jest juz wlaczone."
}

# 3. Zakres: tylko ta jedna skrzynka.
$scope = Get-ManagementScope -Identity $Label -ErrorAction SilentlyContinue
if (-not $scope) {
    # Tuz po wlaczeniu dostosowywania Exchange moze jeszcze przez chwile odmawiac: kilka prob co 30 s.
    $attempt = 0
    while ($true) {
        $attempt++
        try {
            New-ManagementScope -Name $Label -RecipientRestrictionFilter "PrimarySmtpAddress -eq '$Mailbox'" | Out-Null
            break
        } catch {
            if ("$_" -notmatch "Enable-OrganizationCustomization") { throw }
            if ($justEnabled -and $attempt -lt 6) {
                Write-Host "Exchange jeszcze nie widzi zmiany, czekam 30 s (proba $attempt z 5)..."
                Start-Sleep -Seconds 30
            } else {
                # Dostosowywanie jest wlaczone (IsDehydrated = False), ale serwery Exchange jeszcze o tym
                # nie wiedza. To kwestia czasu po stronie Microsoftu, nie blad ustawien.
                Write-Host ""
                Write-Host "POCZEKAJ: dostosowywanie organizacji jest wlaczone, ale Exchange jeszcze nie rozprowadzil tej zmiany."
                Write-Host "Nic wiecej nie zostalo zmienione. Uruchom to samo polecenie ponownie za okolo godzine."
                Disconnect-ExchangeOnline -Confirm:$false
                exit 2
            }
        }
    }
    Write-Host "Utworzono zakres '$Label' (tylko $Mailbox)."
} else {
    Write-Host "Zakres '$Label' juz istnieje: $($scope.RecipientFilter)"
}

# 4. Prawo wysylania poczty w tym zakresie.
$assignment = Get-ManagementRoleAssignment -Identity $Label -ErrorAction SilentlyContinue
if (-not $assignment) {
    New-ManagementRoleAssignment -Name $Label -App $ObjectId -Role "Application Mail.Send" -CustomResourceScope $Label | Out-Null
    Write-Host "Przypisano role 'Application Mail.Send' w zakresie '$Label'."
} else {
    Write-Host "Przypisanie '$Label' juz istnieje."
}

# 5. Sprawdzenie. Oczekiwany wynik: InScope = True dla skrzynki nadawczej, False dla kazdej innej.
Write-Host ""
Write-Host "Sprawdzenie dla $Mailbox (oczekiwane InScope = True):"
Test-ServicePrincipalAuthorization -Identity $ObjectId -Resource $Mailbox | Format-Table RoleName, GrantedPermissions, AllowedResourceScope, InScope -AutoSize

if ($OtherMailbox -ne "") {
    Write-Host "Sprawdzenie dla $OtherMailbox (oczekiwane InScope = False):"
    Test-ServicePrincipalAuthorization -Identity $ObjectId -Resource $OtherMailbox | Format-Table RoleName, GrantedPermissions, AllowedResourceScope, InScope -AutoSize
}

Write-Host "Gotowe. Zmiana uprawnien zaczyna dzialac po 30 minutach do 2 godzin (pamiec podreczna Microsoftu)."
Disconnect-ExchangeOnline -Confirm:$false
