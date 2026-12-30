#!/bin/bash
# usage: build.sh VERSION [FILE]. Writes housekeeping.report.plg, or FILE, which holds every file itself.
# Unraid goes by the file name: keep it housekeeping.report.plg
cd "$(dirname "$0")" || exit 1
V=${1:-$(date +%Y.%m.%d)}; OUT=${2:-housekeeping.report.plg}; N=housekeeping.report; D=/usr/local/emhttp/plugins/$N
{
cat <<X
<?xml version='1.0' standalone='yes'?>
<PLUGIN name="$N" author="nathan1x" version="$V" launch="Settings/HousekeepingReport" icon="list-alt" pluginURL="https://raw.githubusercontent.com/nathan1x/housekeeping-report/main/$N.plg" min="6.12.0">
<CHANGES>
###$V
- VM folders are found when Unraid's VM storage path still names a pool that is gone, and the report says so.
- Appdata folders with the name of an installed plugin are no longer listed: plugins keep data there.
###2026.12.30
- First version: a read-only report of leftover scheduled jobs, share settings, Docker networks, volumes and images, appdata folders and VM folders.
</CHANGES>
X
# Unraid's installer never overwrites a file that exists, so an update has to take the old ones away first
printf '<FILE Run="/bin/bash">\n<INLINE><![CDATA[\nrm -rf %s\n]]></INLINE>\n</FILE>\n' "$D"
for f in default.cfg engine.php action.php HousekeepingReport.page started.sh; do
    m=0644; [[ $f != *.sh ]] || m=0755
    t=$f; [ $f != started.sh ] || t=event/started
    grep -q ']]>' "src/$f" && { echo "$f holds ]]>" >&2; exit 1; }
    printf '<FILE Name="%s/%s" Mode="%s">\n<INLINE><![CDATA[' "$D" "$t" "$m"; sed "s/@VERSION@/$V/" "src/$f"; printf ']]></INLINE>\n</FILE>\n'
done
cat <<X
<FILE Run="/bin/bash">
<INLINE><![CDATA[
mkdir -p /boot/config/plugins/$N
echo "Housekeeping Report is installed. Open it in Settings, Housekeeping Report."
]]></INLINE>
</FILE>
<FILE Run="/bin/bash" Method="remove">
<INLINE><![CDATA[
rm -rf $D /boot/config/plugins/$N /var/run/$N
echo "Housekeeping Report is removed, with its settings and schedule."
]]></INLINE>
</FILE>
</PLUGIN>
X
} > "$OUT"
