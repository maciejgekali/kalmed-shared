# Test skryptu tools\authorize-mailbox.ps1 na atrapie Exchange Online: nic nie laczy sie z Microsoftem,
# modul ExchangeOnlineManagement nie jest ladowany. Uruchomienie (Windows PowerShell 5.1):
#   powershell -ExecutionPolicy Bypass -File C:\Projects\kalmed-shared\tools\tests\authorize-mailbox.mock.ps1
# Kod wyjscia 0 = wszystkie sprawdzenia przeszly.
#
# Komunikaty sa bez polskich znakow celowo: Windows PowerShell 5.1 zle czyta pliki UTF-8 bez BOM.

$ErrorActionPreference = "Stop"
$script = Join-Path (Split-Path -Parent $PSScriptRoot) "authorize-mailbox.ps1"

$APP    = "aaaaaaaa-0000-0000-0000-000000000001"   # client ID aplikacji
$ENT    = "bbbbbbbb-0000-0000-0000-000000000002"   # Object ID ze strony Enterprise application
$WRONG  = "cccccccc-0000-0000-0000-000000000003"   # Object ID ze strony App registration (zly)
$OTHER  = "dddddddd-0000-0000-0000-000000000004"   # client ID innej aplikacji

# --- Atrapa: funkcje o nazwach polecen, ktorych uzywa skrypt (funkcja ma pierwszenstwo przed cmdletem).
function global:Get-Module { param([switch]$ListAvailable, [string]$Name) return $true }
function global:Import-Module { param([string]$Name) }
function global:Install-Module { throw "Install-Module nie powinien byc wolany w tescie" }
function global:Connect-ExchangeOnline { param([bool]$ShowBanner, [switch]$DisableWAM) $global:Calls += "connect" }
function global:Disconnect-ExchangeOnline { param([switch]$Confirm) $global:Calls += "disconnect" }
function global:Get-EXOMailbox {
    param([string]$Identity)
    [pscustomobject]@{ PrimarySmtpAddress = $Identity; RecipientTypeDetails = "SharedMailbox" }
}
function global:Get-ServicePrincipal {
    [CmdletBinding()] param([string]$Identity)
    if ($PSBoundParameters.ContainsKey('Identity')) {
        return $global:Sps | Where-Object { $_.ObjectId -eq $Identity -or $_.AppId -eq $Identity }
    }
    return $global:Sps
}
function global:New-ServicePrincipal {
    param([string]$AppId, [string]$ObjectId, [string]$DisplayName)
    if (@($global:Sps | Where-Object { $_.AppId -eq $AppId }).Count -gt 0) {
        throw "'$ObjectId' can't use ExternalDirectoryObjectId '$AppId' because it's already used."
    }
    $global:Calls += "new-sp:$ObjectId"
    $global:Sps += [pscustomobject]@{ DisplayName = $DisplayName; AppId = $AppId; ObjectId = $ObjectId }
}
function global:Get-OrganizationConfig { [pscustomobject]@{ IsDehydrated = $false } }
function global:Get-ManagementScope { [CmdletBinding()] param([string]$Identity) return $null }
function global:New-ManagementScope {
    param([string]$Name, [string]$RecipientRestrictionFilter)
    $global:Calls += "new-scope:$Name|$RecipientRestrictionFilter"
}
function global:Get-ManagementRoleAssignment { [CmdletBinding()] param([string]$Identity) return $null }
function global:New-ManagementRoleAssignment {
    param([string]$Name, [string]$App, [string]$Role, [string]$CustomResourceScope)
    $global:Calls += "new-assignment:$App|$Role|$CustomResourceScope"
}
function global:Test-ServicePrincipalAuthorization {
    param([string]$Identity, [string]$Resource)
    $global:Calls += "test:$Identity|$Resource"
    [pscustomobject]@{ RoleName = "Application Mail.Send"; GrantedPermissions = "Mail.Send"; AllowedResourceScope = "x"; InScope = $true }
}

$failed = 0
function Check([string]$what, [bool]$ok) {
    if ($ok) { Write-Host "  OK   $what" } else { Write-Host "  BLAD $what"; $script:failed++ }
}
function Run([string]$objectId, [string]$appId = $APP) {
    $global:Calls = @()
    $global:ErrorText = ""
    try {
        & $script -AppId $appId -ObjectId $objectId -Mailbox "second@example.test" -Label "Test scope" -OtherMailbox "other@example.test" | Out-Null
    } catch {
        $global:ErrorText = "$_"
    }
}

Write-Host ""
Write-Host "1. Aplikacji nie ma w Exchange: skrypt tworzy wskaznik z podanym Object ID."
$global:Sps = @()
Run $ENT
Check "bez bledu" ($global:ErrorText -eq "")
Check "wskaznik utworzony z podanym Object ID" ($global:Calls -contains "new-sp:$ENT")
Check "rola przypisana temu Object ID" ($global:Calls -contains "new-assignment:$ENT|Application Mail.Send|Test scope")
Check "zakres tylko dla wskazanej skrzynki" ($global:Calls -contains "new-scope:Test scope|PrimarySmtpAddress -eq 'second@example.test'")

Write-Host ""
Write-Host "2. Aplikacja jest w Exchange pod tym samym Object ID: nic nie tworzy, przypisuje role."
$global:Sps = @([pscustomobject]@{ DisplayName = "First scope"; AppId = $APP; ObjectId = $ENT })
Run $ENT
Check "bez bledu" ($global:ErrorText -eq "")
Check "wskaznik nie tworzony ponownie" (@($global:Calls | Where-Object { $_ -like "new-sp:*" }).Count -eq 0)
Check "rola przypisana temu Object ID" ($global:Calls -contains "new-assignment:$ENT|Application Mail.Send|Test scope")

Write-Host ""
Write-Host "3. Aplikacja jest w Exchange pod innym Object ID niz podany (przypadek z 2026-12-12)."
$global:Sps = @([pscustomobject]@{ DisplayName = "First scope"; AppId = $APP; ObjectId = $ENT })
Run $WRONG
Check "bez bledu" ($global:ErrorText -eq "")
Check "wskaznik nie tworzony ponownie" (@($global:Calls | Where-Object { $_ -like "new-sp:*" }).Count -eq 0)
Check "rola przypisana numerowi zapisanemu w Exchange" ($global:Calls -contains "new-assignment:$ENT|Application Mail.Send|Test scope")
Check "podany, zly numer nie jest nigdzie uzyty" (@($global:Calls | Where-Object { $_ -like "*$WRONG*" }).Count -eq 0)
Check "sprawdzenie koncowe pyta o numer z Exchange" ($global:Calls -contains "test:$ENT|second@example.test")

Write-Host ""
Write-Host "4. To samo, starsza wersja modulu (wlasciwosc ServiceId zamiast ObjectId)."
$global:Sps = @([pscustomobject]@{ DisplayName = "First scope"; AppId = $APP; ServiceId = $ENT })
function global:Get-ServicePrincipal {
    [CmdletBinding()] param([string]$Identity)
    if ($PSBoundParameters.ContainsKey('Identity')) {
        return $global:Sps | Where-Object { $_.ServiceId -eq $Identity -or $_.AppId -eq $Identity }
    }
    return $global:Sps
}
Run $WRONG
Check "bez bledu" ($global:ErrorText -eq "")
Check "rola przypisana numerowi zapisanemu w Exchange" ($global:Calls -contains "new-assignment:$ENT|Application Mail.Send|Test scope")

Write-Host ""
Write-Host "5. Exchange odmawia utworzenia wskaznika z innego powodu: skrypt staje, nic nie przypisuje."
$global:Sps = @([pscustomobject]@{ DisplayName = "Other app"; AppId = $OTHER; ObjectId = "eeeeeeee-0000-0000-0000-000000000005" })
function global:New-ServicePrincipal { param([string]$AppId, [string]$ObjectId, [string]$DisplayName) throw "odmowa atrapy" }
Run $ENT
Check "blad Exchange dochodzi do wlasciciela" ($global:ErrorText -like "*odmowa atrapy*")
Check "zakres i rola nie sa tworzone" (@($global:Calls | Where-Object { $_ -like "new-scope:*" -or $_ -like "new-assignment:*" }).Count -eq 0)

Write-Host ""
if ($failed -gt 0) { Write-Host "NIE PRZESZLO: $failed"; exit 1 }
Write-Host "Wszystkie sprawdzenia przeszly."
exit 0
