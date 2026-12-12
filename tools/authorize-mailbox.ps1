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
#    Exchange zna aplikacje pod jej "Object ID" ze strony Enterprise application. Gdy podany -ObjectId
#    jest inny niz zapisany w Exchange (np. skopiowany ze strony App registration), wyszukanie po nim
#    nic nie znajduje, a New-ServicePrincipal odmawia: "can't use ExternalDirectoryObjectId ... because
#    it's already used" (tak bylo 2026-12-12 przy drugiej skrzynce dla tej samej aplikacji). Dlatego
#    przed utworzeniem wskaznika szukamy aplikacji po client ID i bierzemy Object ID zapisany w Exchange.
function Get-ExchangeObjectId($servicePrincipal) {
    # Nowsze wersje modulu podaja wlasciwosc ObjectId, starsze ServiceId.
    foreach ($name in 'ObjectId', 'ServiceId') {
        $prop = $servicePrincipal.PSObject.Properties[$name]
        if ($prop -and "$($prop.Value)" -ne "") { return "$($prop.Value)" }
    }
    return ""
}

$sp = Get-ServicePrincipal -Identity $ObjectId -ErrorAction SilentlyContinue
if ($sp) {
    Write-Host "Wskaznik aplikacji juz istnieje."
} else {
    $known = @(Get-ServicePrincipal)
    $sameApp = @($known | Where-Object { "$($_.AppId)" -eq $AppId })
    $swapped = @($known | Where-Object { "$($_.AppId)" -eq $ObjectId })
    if ($sameApp.Count -eq 1) {
        $existingId = Get-ExchangeObjectId $sameApp[0]
        if ($existingId -eq "") {
            throw "Aplikacja o client ID $AppId jest juz zapisana w Exchange Online, ale nie da sie odczytac jej Object ID. Przerwano - nic nie zostalo zmienione. Przekaz ten komunikat agentowi."
        }
        Write-Host ""
        Write-Host "UWAGA: aplikacja o tym client ID jest juz zapisana w Exchange Online pod innym Object ID."
        Write-Host ("  nazwa w Exchange:      {0}" -f $sameApp[0].DisplayName)
        Write-Host ("  Object ID w Exchange:  {0}" -f $existingId)
        Write-Host ("  podany -ObjectId:      {0}" -f $ObjectId)
        Write-Host "Podany numer nie pochodzi ze strony 'Enterprise application' tej aplikacji."
        Write-Host "Dalej uzywam numeru zapisanego w Exchange."
        Write-Host ""
        $ObjectId = $existingId
    } elseif ($sameApp.Count -gt 1) {
        throw "W Exchange Online jest wiecej niz jeden wskaznik aplikacji o client ID $AppId. Przerwano - nic nie zostalo zmienione. Przekaz ten komunikat agentowi."
    } elseif ($swapped.Count -gt 0) {
        throw "Numery wygladaja na zamienione: wartosc podana jako -ObjectId jest w Exchange Online numerem client ID aplikacji '$($swapped[0].DisplayName)'. Przerwano - nic nie zostalo zmienione. Uruchom polecenie z numerami w odwrotnej kolejnosci."
    } else {
        try {
            New-ServicePrincipal -AppId $AppId -ObjectId $ObjectId -DisplayName $Label | Out-Null
        } catch {
            Write-Host ""
            Write-Host "Exchange odmowil utworzenia wskaznika aplikacji. Nic nie zostalo zmienione."
            Write-Host "Wskazniki aplikacji zapisane dzis w Exchange Online (same nazwy i numery, bez hasel):"
            $known | Format-Table DisplayName, AppId, ObjectId -AutoSize | Out-String | Write-Host
            Write-Host "Skopiuj agentowi caly ten wynik razem z bledem ponizej."
            throw
        }
        Write-Host "Utworzono wskaznik aplikacji w Exchange Online."
    }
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
#    Aplikacja z prawem do dwoch skrzynek ma dwa przypisania, wiec wynik ma dwa wiersze: skrzynka
#    jest dozwolona, gdy InScope = True stoi w wierszu jej zakresu (kolumna AllowedResourceScope).
Write-Host ""
Write-Host "Sprawdzenie dla $Mailbox (oczekiwane InScope = True w wierszu zakresu '$Label'; inne wiersze moga miec False):"
Test-ServicePrincipalAuthorization -Identity $ObjectId -Resource $Mailbox | Format-Table RoleName, GrantedPermissions, AllowedResourceScope, InScope -AutoSize

if ($OtherMailbox -ne "") {
    Write-Host "Sprawdzenie dla $OtherMailbox (oczekiwane InScope = False w kazdym wierszu):"
    Test-ServicePrincipalAuthorization -Identity $ObjectId -Resource $OtherMailbox | Format-Table RoleName, GrantedPermissions, AllowedResourceScope, InScope -AutoSize
}

Write-Host "Gotowe. Zmiana uprawnien zaczyna dzialac po 30 minutach do 2 godzin (pamiec podreczna Microsoftu)."
Disconnect-ExchangeOnline -Confirm:$false
